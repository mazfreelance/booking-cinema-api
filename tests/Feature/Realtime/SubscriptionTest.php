<?php

/**
 * Task 12.1 – Realtime_Service subscription auth + initial snapshot.
 *
 * Validates:
 * subscribing to a showtime establishes a subscription keyed by showtime id
 * an initial snapshot of every seat's current status is delivered on subscribe
 * a subscription to an unknown showtime is rejected with no partial subscription
 */

use App\Events\SeatSnapshot;
use App\Models\Seat;
use App\Models\SeatStatus;
use App\Models\Showtime;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;

// ──────────────────────────────────────────────────────────────────────────────
// / establish subscription and deliver the initial snapshot
// ──────────────────────────────────────────────────────────────────────────────

describe('POST /api/v1/showtimes/{showtimeId}/subscribe – snapshot', function () {
    it('returns HTTP 200 with the channel keyed by showtime id', function () {
        $showtime = Showtime::factory()->create();

        $this->postJson("/api/v1/showtimes/{$showtime->id}/subscribe")
            ->assertStatus(200)
            ->assertJsonPath('data.channel', "showtime.{$showtime->id}")
            ->assertJsonPath('data.event', 'snapshot');
    });

    it('returns the current status of every seat in the snapshot', function () {
        $showtime = Showtime::factory()->create();
        $hall     = $showtime->hall;

        $seatA = Seat::factory()->forHall($hall)->atPosition('A', 1)->create();
        $seatB = Seat::factory()->forHall($hall)->atPosition('A', 2)->create();
        $seatC = Seat::factory()->forHall($hall)->atPosition('B', 1)->create();

        SeatStatus::factory()->forShowtime($showtime)->forSeat($seatA)->available()->create();
        SeatStatus::factory()->forShowtime($showtime)->forSeat($seatB)->booked()->create();
        SeatStatus::factory()->forShowtime($showtime)->forSeat($seatC)->unavailable()->create();

        $response = $this->postJson("/api/v1/showtimes/{$showtime->id}/subscribe")
            ->assertStatus(200);

        $seats = $response->json('data.seats');
        expect($seats)->toHaveCount(3);

        $byId = collect($seats)->keyBy('seat_id');
        expect($byId[$seatA->id]['status'])->toBe('AVAILABLE');
        expect($byId[$seatB->id]['status'])->toBe('BOOKED');
        expect($byId[$seatC->id]['status'])->toBe('UNAVAILABLE');
    });

    it('overlays live Redis LOCKED state on top of the DB status in the snapshot', function () {
        $showtime = Showtime::factory()->create();
        $seat     = Seat::factory()->forHall($showtime->hall)->create();
        SeatStatus::factory()->forShowtime($showtime)->forSeat($seat)->available()->create();

        try {
            Redis::set("lock:{$showtime->id}:{$seat->id}", 'some-owner-id');
            $redisAvailable = true;
        } catch (\Throwable) {
            $redisAvailable = false;
        }

        $response = $this->postJson("/api/v1/showtimes/{$showtime->id}/subscribe")
            ->assertStatus(200);

        if ($redisAvailable) {
            expect($response->json('data.seats.0.status'))->toBe('LOCKED');
            Redis::del("lock:{$showtime->id}:{$seat->id}");
        } else {
            expect($response->json('data.seats.0.status'))->toBe('AVAILABLE');
        }
    });

    it('returns an empty snapshot when the showtime has no seats', function () {
        $showtime = Showtime::factory()->create();

        $this->postJson("/api/v1/showtimes/{$showtime->id}/subscribe")
            ->assertStatus(200)
            ->assertJsonPath('data.seats', []);
    });

    it('broadcasts a snapshot event on the showtime channel with every seat status', function () {
        Event::fake([SeatSnapshot::class]);

        $showtime = Showtime::factory()->create();
        $seat     = Seat::factory()->forHall($showtime->hall)->create();
        SeatStatus::factory()->forShowtime($showtime)->forSeat($seat)->available()->create();

        $this->postJson("/api/v1/showtimes/{$showtime->id}/subscribe")
            ->assertStatus(200);

        Event::assertDispatched(SeatSnapshot::class, function (SeatSnapshot $event) use ($showtime, $seat) {
            return $event->showtimeId === $showtime->id
                && $event->broadcastOn()->name === "showtime.{$showtime->id}"
                && $event->broadcastAs() === 'snapshot'
                && count($event->seats) === 1
                && $event->seats[0]['seat_id'] === $seat->id
                && $event->seats[0]['status'] === 'AVAILABLE';
        });
    });
});

// ──────────────────────────────────────────────────────────────────────────────
// reject a subscription to an unknown showtime; no partial subscription
// ──────────────────────────────────────────────────────────────────────────────

describe('POST /api/v1/showtimes/{showtimeId}/subscribe – rejection', function () {
    it('returns HTTP 404 for a well-formed UUID with no matching showtime', function () {
        $nonExistentId = Str::uuid()->toString();

        $this->postJson("/api/v1/showtimes/{$nonExistentId}/subscribe")
            ->assertStatus(404);
    });

    it('does not broadcast a snapshot when the subscription is rejected', function () {
        Event::fake([SeatSnapshot::class]);

        $nonExistentId = Str::uuid()->toString();

        $this->postJson("/api/v1/showtimes/{$nonExistentId}/subscribe")
            ->assertStatus(404);

        Event::assertNotDispatched(SeatSnapshot::class);
    });

    it('returns the standard error envelope and no snapshot data on 404', function () {
        $nonExistentId = Str::uuid()->toString();

        $response = $this->postJson("/api/v1/showtimes/{$nonExistentId}/subscribe")
            ->assertStatus(404);

        expect($response->json('error'))->toHaveKeys(['code', 'category', 'message', 'details']);
        expect($response->json('error.category'))->toBe('not_found');
        expect($response->json('data'))->toBeNull();
    });

    it('returns HTTP 422 for a malformed showtime identifier and broadcasts nothing', function () {
        Event::fake([SeatSnapshot::class]);

        $response = $this->postJson('/api/v1/showtimes/not-a-uuid/subscribe')
            ->assertStatus(422);

        expect($response->json('error.category'))->toBe('validation');
        Event::assertNotDispatched(SeatSnapshot::class);
    });
});
