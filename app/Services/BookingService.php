<?php

namespace App\Services;

use App\Enums\OrderStatus;
use App\Enums\SeatStatusEnum;
use App\Events\SeatStatusChanged;
use App\Exceptions\ConflictException;
use App\Exceptions\NotFoundException;
use App\Models\Booking;
use App\Models\Order;
use App\Models\Seat;
use App\Models\SeatStatus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Booking confirmation and retrieval (R13).
 *
 * Confirmation runs inside a single DB transaction with row-level locks
 * (`SELECT ... FOR UPDATE`) on the order's seat_status rows so a concurrent
 * confirm cannot double-book. A seat is considered LOCKED when it holds a live
 * Redis lock owned by the order's customer while its durable status is still
 * AVAILABLE — the seating plan overlays that Redis state as LOCKED (see
 * SeatingPlanController). Confirmation flips those seats LOCKED → BOOKED
 * durably, deletes the Redis locks, creates a globally unique booking
 * reference, records the confirmation email, and is idempotent per order via
 * the unique bookings.order_id constraint.
 *
 * Confirmation flow (design.md — Booking Confirmation):
 * 1. Re-check seats: every seat must be LOCKED; otherwise roll back —
 *      no status change, no booking, error "seats no longer reserved".
 * 2. Flip to BOOKED: set every seat LOCKED → BOOKED durably; delete
 *      the Redis locks.
 * 3. Create booking: generate a unique booking_reference;
 *      return movie title, seat ids, showtime, total paid.
 * 4. Record email: record that a confirmation email is to be sent.
 * 5. Idempotency: a second confirm returns the existing reference
 *      rather than creating a new booking.
 * 6. Failed payment: no booking, seat statuses unchanged, error.
 * 7. Publish a BOOKED seat.updated event per seat.
 *
 */
class BookingService
{
    public function __construct(private readonly LockService $lockService) {}

    /**
     * Confirm a booking for an order whose payment has succeeded.
     *
     * Idempotent: if a booking already exists for the order, the existing
     * confirmation is returned without creating a new booking or touching any
     * seat status.
     *
     * @param  string  $orderId  UUID of the order to confirm
     * @return array<string, mixed>  The booking confirmation payload
     *
     * @throws NotFoundException  the order does not exist
     * @throws ConflictException payment was not successful or one or
     * more seats are no longer reserved
     */
    public function confirm(string $orderId): array
    {
        $order = Order::with([
            'booking',
            'orderLineItems',
            'showtime.movie',
            'showtime.hall.cinema.location',
        ])->find($orderId);

        if ($order === null) {
            throw new NotFoundException('Order not found.');
        }

        // idempotency: a booking already exists, return it unchanged. The
        // Redis locks were deleted on the first confirm, so the re-check below is
        // intentionally skipped on replay.
        if ($order->booking !== null) {
            return $this->buildConfirmation($order->booking, $order);
        }

        // confirmation requires a successful payment. Payment success is
        // what sets the order to CONFIRMED; any other state means the payment was
        // not successful, so no booking is created and seat statuses are unchanged.
        if ($order->status !== OrderStatus::Confirmed) {
            throw new ConflictException(
                'The payment for this order was not successful; the booking cannot be confirmed.',
                ['order_id' => $order->id, 'status' => $order->status->value],
            );
        }

        $seatIds = $order->orderLineItems
            ->where('kind', 'TICKET')
            ->pluck('ref_id')
            ->values()
            ->all();

        // The DB transaction with row-level locks makes the re-check + flip atomic:
        // a concurrent confirm cannot observe the seats as LOCKED and double-book.
        $booking = DB::transaction(function () use ($order, $seatIds): Booking {
            // Row-level locks on the affected seat_status rows (SELECT ... FOR UPDATE).
            $seatStatuses = SeatStatus::where('showtime_id', $order->showtime_id)
                ->whereIn('seat_id', $seatIds)
                ->lockForUpdate()
                ->get()
                ->keyBy('seat_id');

            // every seat must currently be LOCKED: a live Redis lock owned
            // by the order's customer, with the durable status still AVAILABLE (a
            // BOOKED / UNAVAILABLE durable status means it is no longer reserved by
            // this lock).
            $notReserved = [];

            foreach ($seatIds as $seatId) {
                $status  = $seatStatuses->get($seatId);
                $payload = $this->lockService->getLockPayload($order->showtime_id, $seatId);

                $isLocked = $status !== null
                    && $status->status === SeatStatusEnum::Available
                    && $payload !== null
                    && ($payload['customer_id'] ?? null) === $order->customer_id;

                if (! $isLocked) {
                    $notReserved[] = $seatId;
                }
            }

            if ($notReserved !== []) {
                // Roll back the transaction: no status change, no booking.
                throw new ConflictException(
                    'One or more seats are no longer reserved; the booking cannot be confirmed.',
                    ['unreserved_seats' => array_values($notReserved)],
                );
            }

            // flip every seat LOCKED → BOOKED durably.
            foreach ($seatIds as $seatId) {
                $status             = $seatStatuses->get($seatId);
                $status->status     = SeatStatusEnum::Booked;
                $status->updated_at = now();
                $status->save();
            }

            // create the booking with a globally unique reference
            // and record that the confirmation email is to be sent.
            return Booking::create([
                'order_id'          => $order->id,
                'booking_reference' => $this->generateBookingReference(),
                'total_paid'        => $order->total,
                'email_recorded'    => true,
                'created_at'        => now(),
            ]);
        });

        // Delete the Redis locks and broadcast the BOOKED transition after the
        // durable commit so subscribers never see BOOKED before it is persisted
        //. The seats are now BOOKED in the system of record, so the lock
        // keys are no longer needed.
        foreach ($seatIds as $seatId) {
            $this->lockService->deleteLock($order->showtime_id, $seatId);
            SeatStatusChanged::dispatch($order->showtime_id, $seatId, SeatStatusEnum::Booked);
        }

        $order->setRelation('booking', $booking);

        return $this->buildConfirmation($booking, $order);
    }

    /**
     * Retrieve a confirmation by its booking reference.
     *
     * @return array<string, mixed>
     *
     * @throws NotFoundException  no booking matches the reference
     */
    public function retrieve(string $bookingReference): array
    {
        $booking = Booking::with([
            'order.orderLineItems',
            'order.showtime.movie',
            'order.showtime.hall.cinema.location',
        ])->where('booking_reference', $bookingReference)->first();

        if ($booking === null) {
            throw new NotFoundException('Booking not found.');
        }

        return $this->buildConfirmation($booking, $booking->order);
    }

    // -------------------------------------------------------------------------
    // Private helpers
    // -------------------------------------------------------------------------

    /**
     * Build the confirmation payload: movie title, seat identifiers, showtime,
     * and total amount paid.
     *
     * @return array<string, mixed>
     */
    private function buildConfirmation(Booking $booking, Order $order): array
    {
        $showtime = $order->showtime;
        $hall     = $showtime?->hall;
        $cinema   = $hall?->cinema;
        $location = $cinema?->location;

        $seatIds = $order->orderLineItems
            ->where('kind', 'TICKET')
            ->pluck('ref_id')
            ->values()
            ->all();

        $seats = Seat::whereIn('id', $seatIds)->get()->keyBy('id');

        $seatList = array_map(static function (string $seatId) use ($seats): array {
            $seat = $seats->get($seatId);

            return [
                'seat_id' => $seatId,
                'label'   => $seat ? "{$seat->row_letter}{$seat->column_number}" : null,
            ];
        }, $seatIds);

        return [
            'booking_reference' => $booking->booking_reference,
            'order_id'          => $order->id,
            'movie_title'       => $showtime?->movie?->title,
            'seats'             => $seatList,
            'seat_ids'          => $seatIds,
            'showtime'          => [
                'showtime_id'   => $showtime?->id,
                'screen_format' => $hall?->screen_format,
                'cinema'        => $cinema?->name,
                'location'      => $location?->name,
                'date'          => $showtime?->start_time?->toDateString(),
                'start_time'    => $showtime?->start_time?->toIso8601String(),
                'end_time'      => $showtime?->end_time?->toIso8601String(),
            ],
            'total_paid'        => $booking->total_paid,
            'email_recorded'    => (bool) $booking->email_recorded,
        ];
    }

    /**
     * Generate a booking reference that is unique across all bookings.
     * The unique bookings.booking_reference constraint is the storage-level
     * backstop; this pre-check avoids a collision in all but pathological races.
     */
    private function generateBookingReference(): string
    {
        do {
            $reference = 'BK-' . Str::upper(Str::random(10));
        } while (Booking::where('booking_reference', $reference)->exists());

        return $reference;
    }
}
