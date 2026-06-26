<?php

/**
 * Task 15.4 – Property test: booking references are globally unique.
 *
 * Property 29: Booking references are globally unique
 * Feature: cinema-booking-api, Property 29: Booking references are globally unique
 * **Validates: Requirements 13.2**
 *
 * For any sequence of created bookings, the booking references are pairwise
 * distinct (globally unique across all bookings).
 *
 * Booking references are minted by BookingService::confirm() via
 * generateBookingReference() ('BK-' + random, with a uniqueness pre-check),
 * backed by the unique bookings.booking_reference DB constraint. Confirmation
 * requires every ticket seat to be LOCKED — a live Redis lock owned by the
 * order's customer over an AVAILABLE durable status — and the order to be
 * CONFIRMED. These tests therefore run against a **real Redis** instance (same
 * approach as Property 22/23/25/26) and are skipped automatically when Redis is
 * unavailable.
 *
 * @group cinema-booking-api
 */

namespace Tests\Feature\Order;

use App\Enums\OrderStatus;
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
 * Feature: cinema-booking-api, Property 29: Booking references are globally unique
 * Validates: Requirements 13.2
 *
 * @group cinema-booking-api
 */
class Property29UniqueBookingReferencesTest extends TestCase
{
    use RefreshDatabase;
    use TestTrait;

    /** Monotonic counter used to assign globally-unique seat positions within the hall. */
    private int $seatCounter = 0;

    protected function setUp(): void
    {
        parent::setUp();

        Event::fake();
        $this->checkRedisAvailability();
    }

    /**
     * Property 29: confirming many independently generated orders mints a distinct
     * booking_reference for every booking. After each generated batch of
     * confirmations, every booking_reference persisted across the whole bookings
     * table is pairwise distinct — and references accumulate across iterations, so
     * uniqueness is asserted over a growing population of bookings.
     *
     * Feature: cinema-booking-api, Property 29: Booking references are globally unique
     * **Validates: Requirements 13.2**
     */
    public function test_booking_references_are_globally_unique(): void
    {
        $bookingService = app(BookingService::class);
        $orderService   = app(OrderService::class);
        $lockService    = app(LockService::class);

        // A single shared showtime/hall keeps the generated population focused on
        // bookings (and avoids exhausting the unique cinema/location name pools
        // across many iterations). Seats get globally-unique positions so every
        // generated order draws from a disjoint set of seats.
        $showtime = Showtime::factory()->create();

        $this
            ->limitTo(erisRepeat())
            ->forAll(
                // Number of bookings to create and confirm in this iteration (1–4).
                Generators::choose(1, 4),
                // Number of ticket seats per order (1–3).
                Generators::choose(1, 3),
                // Seed used to derive unique per-customer identifiers.
                Generators::choose(1, 1_000_000),
            )
            ->then(function (int $bookingCount, int $seatsPerOrder, int $seed) use (
                $bookingService,
                $orderService,
                $lockService,
                $showtime,
            ) {
                $newReferences = [];

                for ($b = 0; $b < $bookingCount; $b++) {
                    $customerId = "customer-{$seed}-{$b}-" . uniqid('', true);

                    $seatIds = $this->seedLockedSeats(
                        $lockService,
                        $showtime,
                        $customerId,
                        $seatsPerOrder,
                    );

                    // Assemble the PENDING order across the locked seats.
                    $summary = $orderService->assemble($showtime->id, $seatIds, [], null, $customerId);
                    $order   = Order::findOrFail($summary['order_id']);

                    // A successful payment is what flips the order to CONFIRMED;
                    // set it directly so confirmation's gate passes.
                    $order->status = OrderStatus::Confirmed;
                    $order->save();

                    // Confirm the booking — mints the booking_reference and
                    // releases the Redis locks.
                    $confirmation = $bookingService->confirm($order->id);

                    $reference = $confirmation['booking_reference'];
                    $this->assertIsString($reference);
                    $this->assertStringStartsWith('BK-', $reference);

                    $newReferences[] = $reference;
                }

                // Every reference minted in this batch is distinct.
                $this->assertSame(
                    count($newReferences),
                    count(array_unique($newReferences)),
                    'Booking references minted in a single batch must be pairwise distinct.',
                );

                // Globally unique across every booking persisted so far (this
                // population grows across eris iterations).
                $allReferences = Booking::pluck('booking_reference')->all();
                $this->assertSame(
                    count($allReferences),
                    count(array_unique($allReferences)),
                    'Every booking_reference must be globally unique across all bookings.',
                );
            });
    }

    // -------------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------------

    /**
     * Create `$seatCount` distinct AVAILABLE seats on the showtime, each
     * live-locked by `$customerId`, so the order can be assembled and confirmed.
     * Seat positions are drawn from a monotonic counter so they never collide
     * with seats created for any other generated order.
     *
     * @return array<int, string> the locked seat ids
     */
    private function seedLockedSeats(
        LockService $lockService,
        Showtime $showtime,
        string $customerId,
        int $seatCount,
    ): array {
        $hall    = $showtime->hall;
        $seatIds = [];

        for ($i = 0; $i < $seatCount; $i++) {
            $n = $this->seatCounter++;

            $seat = Seat::factory()->forHall($hall)->atPosition(
                chr(ord('A') + intdiv($n, 100)),
                ($n % 100) + 1,
            )->create();

            SeatStatus::factory()
                ->forShowtime($showtime)
                ->forSeat($seat)
                ->available()
                ->create(['price' => '3500.00']);

            Redis::del($lockService->lockKey($showtime->id, $seat->id));
            $acquired = $lockService->acquire($showtime->id, $seat->id, $customerId);
            $this->assertIsArray(
                $acquired,
                "Failed to acquire a live lock for seat {$seat->id}: " . print_r($acquired, true),
            );

            $seatIds[] = $seat->id;
        }

        return $seatIds;
    }

    private function checkRedisAvailability(): void
    {
        try {
            Redis::ping();
        } catch (\Throwable $e) {
            $this->markTestSkipped(
                'Real Redis required for Property 29 but is unavailable: ' . $e->getMessage(),
            );
        }
    }
}
