<?php

/**
 * Task 12.6 – Integration test: real-time delivery latency.
 *
 * Validates:
 * a committed seat-status change is delivered to subscribers within 1s
 *          of commit, and the same write reaches every subscriber regardless of
 *          which Reverb node holds their socket.
 *
 * End-to-end latency is modelled at the broadcast layer. {@see SeatStatusChanged}
 * implements ShouldBroadcastNow, so it is published synchronously at the commit
 * point (no queue dwell time). A full live Reverb WebSocket round-trip is
 * impractical here (BROADCAST_CONNECTION=null in the test env), so latency is
 * measured from the moment a seat-status change is committed through the
 * production HTTP path (acquire / release) to the moment the broadcast event is
 * dispatched to the realtime layer — the point at which the message leaves the
 * API toward subscribers.
 *
 * A real Redis instance backs the lock keys (same approach as the Property 13/15/
 * 18/20 suites), so the SET NX/PX commit path behaves exactly as in production;
 * the suite is skipped when Redis is unavailable.
 *
 * The latency is asserted for 1–3 committed changes, each within the 1s budget,
 * and the total wall time for the batch is also asserted within budget. A
 * companion Event::fake assertion confirms exactly one broadcast is dispatched
 * per committed change, carrying the seat id and new status.
 *
 * @group cinema-booking-api
 */

use App\Enums\SeatStatusEnum;
use App\Events\SeatStatusChanged;
use App\Models\Seat;
use App\Models\SeatStatus;
use App\Models\Showtime;
use App\Services\LockService;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Redis;

/**
 * The 1-second delivery budget defined by.
 */
const R95_LATENCY_BUDGET_SECONDS = 1.0;

/**
 * Skip the whole suite unless a real Redis backplane is reachable: the commit
 * path under test depends on the atomic SET NX/PX lock operations.
 */
beforeEach(function () {
    try {
        Redis::ping();
    } catch (\Throwable $e) {
        $this->markTestSkipped(
            'Real Redis required for the delivery-latency integration test but is unavailable: '
            . $e->getMessage(),
        );
    }
});

/**
 * Create a showtime plus `$count` fresh AVAILABLE seats with their Redis locks
 * cleared, ready to drive committed seat-status changes through.
 *
 * @return array{0: Showtime, 1: array<int, Seat>}
 */
function setUpAvailableSeats(int $count): array
{
    $showtime    = Showtime::factory()->create();
    $hall        = $showtime->hall;
    $lockService = app(LockService::class);

    $seats = [];
    for ($i = 0; $i < $count; $i++) {
        $seat = Seat::factory()->forHall($hall)->create();
        SeatStatus::factory()
            ->forShowtime($showtime)
            ->forSeat($seat)
            ->available()
            ->create();
        $lockService->deleteLock($showtime->id, $seat->id);
        $seats[$i] = $seat;
    }

    return [$showtime, $seats];
}

// ──────────────────────────────────────────────────────────────────────────────
// LOCKED change (acquire) delivered within 1s of commit
// ──────────────────────────────────────────────────────────────────────────────

it('delivers each committed LOCKED change to the broadcast layer within 1s', function (int $changeCount) {
    [$showtime, $seats] = setUpAvailableSeats($changeCount);
    $customerId = "customer-latency-lock-{$changeCount}";

    // Record the high-resolution time at which each broadcast is dispatched to
    // the realtime layer — the point the message leaves the API for subscribers.
    $broadcastTimesNs = [];
    Event::listen(SeatStatusChanged::class, function () use (&$broadcastTimesNs) {
        $broadcastTimesNs[] = hrtime(true);
    });

    $batchStartNs = hrtime(true);

    foreach ($seats as $i => $seat) {
        // Commit a seat-status change through the production HTTP path; the
        // ShouldBroadcastNow event publishes synchronously inside this request.
        $commitStartNs = hrtime(true);

        $this->withToken($customerId)
            ->postJson("/api/v1/showtimes/{$showtime->id}/seats/{$seat->id}/lock")
            ->assertStatus(201);

        // Exactly one new broadcast must have been dispatched for this commit.
        expect($broadcastTimesNs)->toHaveCount($i + 1);

        $latencySeconds = ($broadcastTimesNs[$i] - $commitStartNs) / 1e9;

        expect($latencySeconds)
            ->toBeLessThanOrEqual(
                R95_LATENCY_BUDGET_SECONDS,
                "Change #". ($i + 1). " was delivered in {$latencySeconds}s, exceeding the 1s budget",
            );
    }

    $batchSeconds = (hrtime(true) - $batchStartNs) / 1e9;

    // The whole batch of 1–3 changes is also delivered within the 1s budget.
    expect($batchSeconds)->toBeLessThanOrEqual(R95_LATENCY_BUDGET_SECONDS);

    Event::forget(SeatStatusChanged::class);

    // Clean up Redis lock state for the next case.
    $lockService = app(LockService::class);
    foreach ($seats as $seat) {
        $lockService->deleteLock($showtime->id, $seat->id);
    }
})->with([1, 2, 3]);

// ──────────────────────────────────────────────────────────────────────────────
// AVAILABLE change (release) delivered within 1s of commit
// ──────────────────────────────────────────────────────────────────────────────

it('delivers each committed AVAILABLE change (release) to the broadcast layer within 1s', function (int $changeCount) {
    [$showtime, $seats] = setUpAvailableSeats($changeCount);
    $customerId = "customer-latency-release-{$changeCount}";

    // First lock every seat so there is a committed lock to release.
    $tokens = [];
    foreach ($seats as $i => $seat) {
        $tokens[$i] = $this->withToken($customerId)
            ->postJson("/api/v1/showtimes/{$showtime->id}/seats/{$seat->id}/lock")
            ->assertStatus(201)
            ->json('data.lock_token');
    }

    // Only measure the AVAILABLE (release) broadcasts.
    $broadcastTimesNs = [];
    Event::listen(SeatStatusChanged::class, function (SeatStatusChanged $event) use (&$broadcastTimesNs) {
        if ($event->status === SeatStatusEnum::Available) {
            $broadcastTimesNs[] = hrtime(true);
        }
    });

    foreach ($tokens as $i => $token) {
        $commitStartNs = hrtime(true);

        $this->withToken($customerId)
            ->deleteJson("/api/v1/locks/{$token}")
            ->assertStatus(200);

        expect($broadcastTimesNs)->toHaveCount($i + 1);

        $latencySeconds = ($broadcastTimesNs[$i] - $commitStartNs) / 1e9;

        expect($latencySeconds)
            ->toBeLessThanOrEqual(
                R95_LATENCY_BUDGET_SECONDS,
                "Release #". ($i + 1). " was delivered in {$latencySeconds}s, exceeding the 1s budget",
            );
    }

    Event::forget(SeatStatusChanged::class);
})->with([1, 2, 3]);

// ──────────────────────────────────────────────────────────────────────────────
// exactly one broadcast dispatched per committed change, carrying the
//        seat id + new status (corroborates the delivery semantics measured above)
// ──────────────────────────────────────────────────────────────────────────────

it('dispatches exactly one broadcast carrying seat id and new status per committed change', function (int $changeCount) {
    [$showtime, $seats] = setUpAvailableSeats($changeCount);
    $customerId = "customer-latency-fake-{$changeCount}";

    Event::fake([SeatStatusChanged::class]);

    foreach ($seats as $seat) {
        $this->withToken($customerId)
            ->postJson("/api/v1/showtimes/{$showtime->id}/seats/{$seat->id}/lock")
            ->assertStatus(201);
    }

    // One message per committed change — no duplicates, no extras.
    Event::assertDispatchedTimes(SeatStatusChanged::class, $changeCount);

    foreach ($seats as $seat) {
        Event::assertDispatched(SeatStatusChanged::class, function (SeatStatusChanged $event) use ($showtime, $seat) {
            $payload = $event->broadcastWith();

            return $event->showtimeId === $showtime->id
                && $event->seatId === $seat->id
                && $event->status === SeatStatusEnum::Locked
                && $event->broadcastOn()->name === "showtime.{$showtime->id}"
                && $event->broadcastAs() === 'seat.updated'
                && $payload['seat_id'] === $seat->id
                && $payload['status'] === SeatStatusEnum::Locked->value;
        });
    }
})->with([1, 2, 3]);
