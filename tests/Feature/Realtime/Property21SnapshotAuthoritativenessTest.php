<?php

/**
 * Task 12.5 – Property test: a subscription snapshot reflects the current
 * authoritative seat statuses.
 *
 * Property 21: A subscription snapshot reflects the current authoritative seat statuses
 * Feature: cinema-booking-api, Property 21: A subscription snapshot reflects the current authoritative seat statuses
 * **Validates: Requirements 9.4, 9.7**
 *
 * Property text (design.md):
 *   For any showtime and any subscription (including a re-subscription after
 *   missed messages), the delivered snapshot contains every seat with a status
 *   equal to the current authoritative status of that seat — the merge of the
 *   durable DB status overlaid with live Redis LOCKED state.
 *
 * Strategy: a real Redis instance backs the live LOCKED overlay (same approach as
 * Properties 13, 15, 18, 20), so the durable-vs-live merge behaves exactly as in
 * production. The suite is skipped when Redis is unavailable.
 *
 * Each generated case seeds a showtime with a randomised mix of seats:
 *   - durable AVAILABLE / BOOKED / UNAVAILABLE statuses persisted in the DB
 *   - a subset of the AVAILABLE seats also carry a live Redis lock
 *     (lock:{showtimeId}:{seatId}), which must surface as LOCKED in the snapshot.
 * Locks are only placed on AVAILABLE seats — the authoritative merge overlays
 * LOCKED on top of durable AVAILABLE, while durable BOOKED / UNAVAILABLE are
 * preserved as-is.
 *
 * The snapshot is asserted through BOTH the SeatSnapshotService (the shared
 * source of truth,) and the subscribe endpoint, called twice to model an
 * initial subscription followed by a re-subscription after missed messages
 * — both deliveries must equal the same authoritative status for every
 * seat. Event::fake() suppresses the real broadcast (the endpoint emits the
 * ShouldBroadcastNow SeatSnapshot event).
 *
 * @group cinema-booking-api
 */

namespace Tests\Feature\Realtime;

use App\Enums\SeatStatusEnum;
use App\Models\Seat;
use App\Models\SeatStatus;
use App\Models\Showtime;
use App\Services\SeatSnapshotService;
use Eris\Generators;
use Eris\TestTrait;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Redis;
use Tests\TestCase;

/**
 * Feature: cinema-booking-api, Property 21: A subscription snapshot reflects the current authoritative seat statuses
 * Validates: Requirements 9.4, 9.7
 *
 * @group cinema-booking-api
 */
class Property21SnapshotAuthoritativenessTest extends TestCase
{
    use RefreshDatabase;
    use TestTrait;

    /** Durable statuses that can be persisted in the DB (LOCKED is live-only). */
    private const DURABLE_STATUSES = [
        SeatStatusEnum::Available,
        SeatStatusEnum::Booked,
        SeatStatusEnum::Unavailable,
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->checkRedisAvailability();
    }

    /**
     * Property 21: For any showtime whose seats carry an arbitrary mix of durable
     * statuses (AVAILABLE / BOOKED / UNAVAILABLE) with live Redis locks on a
     * subset of the AVAILABLE seats, the subscription snapshot:
     *   - contains every configured seat exactly once (no omissions, no duplicates), and
     *   - reports each seat's authoritative status — the merge of durable DB
     * status overlaid with live Redis LOCKED state — and delivers that
     * same truth on a subsequent re-subscription.
     *
     * Feature: cinema-booking-api, Property 21: A subscription snapshot reflects the current authoritative seat statuses
     * **Validates: Requirements 9.4, 9.7**
     */
    public function test_subscription_snapshot_reflects_authoritative_seat_statuses(): void
    {
        // Created once; the expensive factory chain is reused across iterations.
        $showtime        = Showtime::factory()->create();
        $hall            = $showtime->hall;
        $snapshotService = app(SeatSnapshotService::class);

        $this
            ->limitTo(erisRepeat())
            ->forAll(
                Generators::choose(1, 12),         // number of seats in the showtime
                Generators::choose(1, 1_000_000),  // seed for the per-seat status/lock mix
            )
            ->then(function (int $seatCount, int $seed) use ($snapshotService, $showtime, $hall) {
                Event::fake();
                $this->resetState($showtime, $hall);

                // Deterministic per-seat status + lock decisions from the seed.
                mt_srand($seed);

                /** @var array<string, string> $expected seat_id => authoritative status value */
                $expected   = [];
                $lockedKeys = [];

                for ($i = 0; $i < $seatCount; $i++) {
                    $rowLetter    = chr(ord('A') + intdiv($i, 10));
                    $columnNumber = ($i % 10) + 1;

                    $durable = self::DURABLE_STATUSES[mt_rand(0, count(self::DURABLE_STATUSES) - 1)];

                    $seat = Seat::factory()->forHall($hall)->atPosition($rowLetter, $columnNumber)->create();

                    SeatStatus::factory()
                        ->forShowtime($showtime)
                        ->forSeat($seat)
                        ->create(['status' => $durable]);

                    // Live Redis LOCKED overlay only applies to AVAILABLE seats; when
                    // present it must win over the durable AVAILABLE status.
                    $applyLock = $durable === SeatStatusEnum::Available && mt_rand(0, 1) === 1;

                    if ($applyLock) {
                        $key = "lock:{$showtime->id}:{$seat->id}";
                        Redis::set($key, "owner-{$seed}");
                        $lockedKeys[] = $key;
                        $expected[$seat->id] = SeatStatusEnum::Locked->value;
                    } else {
                        $expected[$seat->id] = $durable->value;
                    }
                }

                // --- 1) SeatSnapshotService — the shared authoritative source ---
                $serviceSnapshot = $snapshotService->statusesFor($showtime->id);
                $this->assertSnapshotMatchesAuthoritative(
                    $serviceSnapshot,
                    $expected,
                    "SeatSnapshotService snapshot (seed {$seed})",
                );

                // --- 2) Initial subscription via the endpoint ---
                $first = $this->postJson("/api/v1/showtimes/{$showtime->id}/subscribe");
                $first->assertStatus(200);
                $this->assertSnapshotMatchesAuthoritative(
                    $first->json('data.seats'),
                    $expected,
                    "initial subscription snapshot (seed {$seed})",
                );

                // --- 3) Re-subscription after missed messages — same truth ---
                $second = $this->postJson("/api/v1/showtimes/{$showtime->id}/subscribe");
                $second->assertStatus(200);
                $this->assertSnapshotMatchesAuthoritative(
                    $second->json('data.seats'),
                    $expected,
                    "re-subscription snapshot (seed {$seed})",
                );

                // Clean up the live Redis locks for the next generated case.
                foreach ($lockedKeys as $key) {
                    Redis::del($key);
                }
            });
    }

    // -------------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------------

    /**
     * Assert a snapshot contains every expected seat exactly once and that each
     * seat's status equals the authoritative merge.
     *
     * @param  array<int, array{seat_id: string, status: string}>  $snapshot
     * @param  array<string, string>  $expected  seat_id => authoritative status
     */
    private function assertSnapshotMatchesAuthoritative(array $snapshot, array $expected, string $label): void
    {
        $seatIds = array_column($snapshot, 'seat_id');

        // No omissions: one entry per configured seat.
        $this->assertCount(
            count($expected),
            $snapshot,
            "{$label}: expected " . count($expected) . ' seat(s), got ' . count($snapshot),
        );

        // No duplicates: every seat appears exactly once.
        $this->assertCount(
            count($expected),
            array_unique($seatIds),
            "{$label}: snapshot contains duplicate seat_id(s)",
        );

        $byId = [];
        foreach ($snapshot as $entry) {
            $byId[$entry['seat_id']] = $entry['status'];
        }

        foreach ($expected as $seatId => $authoritativeStatus) {
            // No omissions: every configured seat is present.
            $this->assertArrayHasKey(
                $seatId,
                $byId,
                "{$label}: seat {$seatId} is missing from the snapshot",
            );

            // Authoritative merge: Redis LOCKED overlay wins over durable AVAILABLE,
            // durable BOOKED / UNAVAILABLE preserved.
            $this->assertSame(
                $authoritativeStatus,
                $byId[$seatId],
                "{$label}: seat {$seatId} status must equal the authoritative merge",
            );
        }
    }

    private function resetState(Showtime $showtime, $hall): void
    {
        SeatStatus::where('showtime_id', $showtime->id)->delete();
        Seat::where('hall_id', $hall->id)->delete();
    }

    private function checkRedisAvailability(): void
    {
        try {
            Redis::ping();
        } catch (\Throwable $e) {
            $this->markTestSkipped(
                'Real Redis required for Property 21 but is unavailable: ' . $e->getMessage(),
            );
        }
    }
}
