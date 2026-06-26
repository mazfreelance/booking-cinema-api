<?php

/**
 * Task 15.5 – Property test: confirmation is atomic when seats are no longer reserved.
 *
 * Property 30: Confirmation is atomic when seats are no longer reserved
 * Feature: cinema-booking-api, Property 30: Confirmation is atomic when seats are no longer reserved
 * **Validates: Requirements 13.5**
 *
 * For any order in which at least one seat is not in LOCKED status at confirmation
 * time, the confirmation is rejected, every seat status in the order is left
 * unchanged, and no booking is created (design.md — Property 30).
 *
 * A seat is "LOCKED" (reserved) at confirmation time iff it holds a live Redis lock
 * owned by the order's customer while its durable status is still AVAILABLE
 * (BookingService::confirm). A seat therefore becomes "no longer reserved" when:
 *   - its Redis lock is deleted (expired / lost), or
 *   - its durable seat_status is flipped to BOOKED or UNAVAILABLE.
 *
 * The re-check is enforced against live Redis locks, so these tests run against a
 * **real Redis** instance (same approach as Property 25/26) and are skipped
 * automatically when Redis is unavailable.
 *
 * @group cinema-booking-api
 */

namespace Tests\Feature\Order;

use App\Enums\OrderStatus;
use App\Enums\SeatStatusEnum;
use App\Exceptions\ConflictException;
use App\Models\Booking;
use App\Models\Order;
use App\Models\Seat;
use App\Models\SeatStatus;
use App\Models\Showtime;
use App\Services\BookingService;
use App\Services\LockService;
use App\Services\OrderService;
use Eris\Generators;
use Eris\TestTrait;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Redis;
use Tests\TestCase;

/**
 * Feature: cinema-booking-api, Property 30: Confirmation is atomic when seats are no longer reserved
 * Validates: Requirements 13.5
 *
 * @group cinema-booking-api
 */
class Property30AtomicConfirmationTest extends TestCase
{
    use RefreshDatabase;
    use TestTrait;

    /** Per-seat fate used to compose a generated scenario. */
    private const KEEP = 0;          // live lock + AVAILABLE => still reserved (LOCKED)
    private const EXPIRE = 1;        // Redis lock deleted => no longer reserved
    private const MARK_BOOKED = 2;   // durable status flipped to BOOKED => no longer reserved
    private const MARK_UNAVAILABLE = 3; // durable status flipped to UNAVAILABLE => no longer reserved

    protected function setUp(): void
    {
        parent::setUp();

        Event::fake();
        $this->checkRedisAvailability();
    }

    /**
     * Property 30: BookingService::confirm() throws a ConflictException identifying exactly
     * the unreserved seats, leaves every seat status in the order unchanged, and creates no
     * booking, whenever at least one of the order's seats is no longer reserved at
     * confirmation time.
     *
     * Feature: cinema-booking-api, Property 30: Confirmation is atomic when seats are no longer reserved
     * **Validates: Requirements 13.5**
     */
    public function test_confirm_is_atomic_when_a_seat_is_no_longer_reserved(): void
    {
        $showtime       = Showtime::factory()->create();
        $hall           = $showtime->hall;
        $lockService    = app(LockService::class);
        $bookingService = app(BookingService::class);

        $this
            ->limitTo(erisRepeat())
            ->forAll(
                // Number of ticket seats on the order (1–5).
                Generators::choose(1, 5),
                // Seed used to deterministically derive each seat's fate.
                Generators::choose(1, 1_000_000),
            )
            ->then(function (int $seatCount, int $seed) use ($lockService, $bookingService, $showtime, $hall) {
                $customerId = "customer-{$seed}";

                [$order, $seatIds, $unreservedSeats] = $this->seedConfirmedOrderThenUnreserve(
                    $lockService,
                    $showtime,
                    $hall,
                    $customerId,
                    $seatCount,
                    $seed,
                );

                // Snapshot the durable seat statuses right before confirmation so we can
                // prove nothing changed (atomic rollback — no seat flipped to BOOKED).
                $statusBefore = SeatStatus::where('showtime_id', $showtime->id)
                    ->whereIn('seat_id', $seatIds)
                    ->get()
                    ->mapWithKeys(fn (SeatStatus $s) => [$s->seat_id => $s->status->value])
                    ->all();

                $bookingsBefore = Booking::where('order_id', $order->id)->count();

                try {
                    $bookingService->confirm($order->id);
                    $this->fail('Expected a ConflictException when a seat is no longer reserved.');
                } catch (ConflictException $e) {
                    // the conflict identifies exactly the seats no longer reserved.
                    $unreserved = $e->getApiDetails()['unreserved_seats'] ?? null;
                    $this->assertIsArray($unreserved, 'ConflictException must carry the unreserved seats.');

                    sort($unreserved);
                    sort($unreservedSeats);
                    $this->assertSame(
                        $unreservedSeats,
                        array_values($unreserved),
                        'unreserved_seats must list exactly the seats that are no longer reserved.',
                    );
                }

                // every seat status in the order is left unchanged (atomic rollback).
                $statusAfter = SeatStatus::where('showtime_id', $showtime->id)
                    ->whereIn('seat_id', $seatIds)
                    ->get()
                    ->mapWithKeys(fn (SeatStatus $s) => [$s->seat_id => $s->status->value])
                    ->all();

                $this->assertSame(
                    $statusBefore,
                    $statusAfter,
                    'A rejected confirmation must leave every seat status unchanged.',
                );

                // No seat that was not already BOOKED may have been flipped to BOOKED.
                foreach ($seatIds as $seatId) {
                    if (($statusBefore[$seatId] ?? null) !== SeatStatusEnum::Booked->value) {
                        $this->assertNotSame(
                            SeatStatusEnum::Booked->value,
                            $statusAfter[$seatId] ?? null,
                            "Seat {$seatId} must not be flipped to BOOKED by a rejected confirmation.",
                        );
                    }
                }

                // no booking is created.
                $this->assertSame(
                    $bookingsBefore,
                    Booking::where('order_id', $order->id)->count(),
                    'A rejected confirmation must create no booking.',
                );
                $this->assertSame(
                    0,
                    Booking::where('order_id', $order->id)->count(),
                    'No booking row may exist for an order whose confirmation was rejected.',
                );

                $this->clearLocks($lockService, $showtime->id, $seatIds);
            });
    }

    // -------------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------------

    /**
     * Assemble a CONFIRMED order whose seats are all live-locked by the customer, then make
     * a seed-derived, non-empty subset of those seats "no longer reserved" — by deleting
     * their Redis lock or flipping their durable status to BOOKED / UNAVAILABLE.
     *
     * @return array{0: Order, 1: array<int, string>, 2: array<int, string>}
     *               [order, seatIds, unreservedSeatIds]
     */
    private function seedConfirmedOrderThenUnreserve(
        LockService $lockService,
        Showtime $showtime,
        $hall,
        string $customerId,
        int $seatCount,
        int $seed,
    ): array {
        // Reset per-iteration state so generated cases stay independent.
        SeatStatus::where('showtime_id', $showtime->id)->delete();
        Seat::where('hall_id', $hall->id)->delete();

        $seatIds = [];

        for ($i = 0; $i < $seatCount; $i++) {
            $seat = Seat::factory()->forHall($hall)->atPosition(
                chr(ord('A') + intdiv($i, 10)),
                ($i % 10) + 1,
            )->create();

            SeatStatus::factory()
                ->forShowtime($showtime)
                ->forSeat($seat)
                ->available()
                ->create(['price' => '3500.00']);

            // Every seat starts live-locked by the order's customer so the order can be
            // assembled and every seat reads as LOCKED at confirmation time.
            Redis::del($lockService->lockKey($showtime->id, $seat->id));
            $acquired = $lockService->acquire($showtime->id, $seat->id, $customerId);
            $this->assertIsArray(
                $acquired,
                "Failed to acquire a live lock for seat {$seat->id}: " . print_r($acquired, true),
            );

            $seatIds[] = $seat->id;
        }

        // Assemble the order, then mark it CONFIRMED (payment success is what sets an order
        // to CONFIRMED — the precondition for confirmation reaching the seat re-check,).
        $orderService = app(OrderService::class);
        $summary      = $orderService->assemble($showtime->id, $seatIds, [], null, $customerId);
        $order        = Order::findOrFail($summary['order_id']);
        $order->status = OrderStatus::Confirmed;
        $order->save();

        // Decide each seat's fate from the seed; guarantee at least one unreserved seat.
        $fates = [];
        for ($i = 0; $i < $seatCount; $i++) {
            $fates[] = intdiv($seed, ($i + 1) * 3 + 1) % 4; // 0..3
        }

        $hasUnreserved = false;
        foreach ($fates as $fate) {
            if ($fate !== self::KEEP) {
                $hasUnreserved = true;
                break;
            }
        }

        if (! $hasUnreserved) {
            // Force at least one seat to become unreserved.
            $forcedIndex = $seed % $seatCount;
            $fates[$forcedIndex] = ($seed % 3) + 1; // EXPIRE | MARK_BOOKED | MARK_UNAVAILABLE
        }

        $unreservedSeats = [];

        foreach ($seatIds as $i => $seatId) {
            switch ($fates[$i]) {
                case self::EXPIRE:
                    // Lock lost / expired after assembly; durable status still AVAILABLE.
                    Redis::del($lockService->lockKey($showtime->id, $seatId));
                    $unreservedSeats[] = $seatId;
                    break;

                case self::MARK_BOOKED:
                    // Durable status flipped to BOOKED (e.g. booked elsewhere).
                    SeatStatus::where('showtime_id', $showtime->id)
                        ->where('seat_id', $seatId)
                        ->update(['status' => SeatStatusEnum::Booked, 'updated_at' => now()]);
                    $unreservedSeats[] = $seatId;
                    break;

                case self::MARK_UNAVAILABLE:
                    // Durable status flipped to UNAVAILABLE.
                    SeatStatus::where('showtime_id', $showtime->id)
                        ->where('seat_id', $seatId)
                        ->update(['status' => SeatStatusEnum::Unavailable, 'updated_at' => now()]);
                    $unreservedSeats[] = $seatId;
                    break;

                case self::KEEP:
                default:
                    // Remains reserved: live lock + AVAILABLE.
                    break;
            }
        }

        return [$order, $seatIds, $unreservedSeats];
    }

    /**
     * Remove any remaining Redis lock keys created during a generated case.
     *
     * @param  array<int, string> $seatIds
     */
    private function clearLocks(LockService $lockService, string $showtimeId, array $seatIds): void
    {
        foreach ($seatIds as $seatId) {
            Redis::del($lockService->lockKey($showtimeId, $seatId));
        }
    }

    private function checkRedisAvailability(): void
    {
        try {
            Redis::ping();
        } catch (\Throwable $e) {
            $this->markTestSkipped(
                'Real Redis required for Property 30 but is unavailable: ' . $e->getMessage(),
            );
        }
    }
}
