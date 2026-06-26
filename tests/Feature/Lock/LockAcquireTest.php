<?php

/**
 * Task 9.1 – POST /api/v1/showtimes/{showtimeId}/seats/{seatId}/lock
 *
 * Validates:
 * lock an AVAILABLE seat → 201 + lock_token + status LOCKED
 * concurrent requests: exactly one winner (atomic Redis NX)
 * seat already LOCKED → 409 SEAT_ALREADY_LOCKED
 * seat already BOOKED → 409 SEAT_ALREADY_BOOKED
 * seat UNAVAILABLE → 409 SEAT_UNAVAILABLE
 * lock TTL = 120 seconds
 */

use App\Enums\SeatStatusEnum;
use App\Models\Seat;
use App\Models\SeatStatus;
use App\Models\Showtime;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;

// ──────────────────────────────────────────────────────────────────────────────
// Helpers
// ──────────────────────────────────────────────────────────────────────────────

/**
 * Configure the Redis mock to simulate a successful SET NX (lock acquired).
 * Additional arbitrary calls (e.g. exists) are allowed to pass through as no-ops.
 */
function mockRedisLockSuccess(): void
{
    Redis::shouldReceive('set')
        ->once()
        ->withArgs(function ($key, $value, $nx, $px, $ttl) {
            return $nx === 'NX' && $px === 'PX' && $ttl === 120000;
        })
        ->andReturn('OK');

    // Allow any other Redis calls without expectations.
    Redis::shouldReceive('exists')->andReturn(0);
    Redis::shouldReceive('get')->andReturn(null);
    Redis::shouldReceive('del')->andReturn(1);
}

/**
 * Configure the Redis mock to simulate a failed SET NX (lock not acquired)
 * followed by an exists check returning 1 (another holder owns the lock).
 */
function mockRedisLockFailedAlreadyLocked(): void
{
    Redis::shouldReceive('set')
        ->once()
        ->andReturn(null); // NX failed

    Redis::shouldReceive('exists')
        ->once()
        ->andReturn(1); // Another customer holds the lock
}

/**
 * Configure the Redis mock to simulate a failed SET NX followed by no Redis key
 * (so we fall through to DB status check).
 */
function mockRedisLockFailedNoKey(): void
{
    Redis::shouldReceive('set')
        ->once()
        ->andReturn(null); // NX failed

    Redis::shouldReceive('exists')
        ->once()
        ->andReturn(0); // Key no longer in Redis — fall back to DB
}

beforeEach(function () {
    Event::fake();
});

// ──────────────────────────────────────────────────────────────────────────────
// locking an AVAILABLE seat succeeds with 201 and a lock_token
// ──────────────────────────────────────────────────────────────────────────────

describe('POST /api/v1/showtimes/{showtimeId}/seats/{seatId}/lock – success', function () {
    it('returns HTTP 201 for an AVAILABLE seat', function () {
        mockRedisLockSuccess();

        $showtime = Showtime::factory()->create();
        $seat     = Seat::factory()->forHall($showtime->hall)->create();
        SeatStatus::factory()->forShowtime($showtime)->forSeat($seat)->available()->create();

        $response = $this->withToken('customer-abc')
            ->postJson("/api/v1/showtimes/{$showtime->id}/seats/{$seat->id}/lock")
            ->assertStatus(201);

        $data = $response->json('data');
        expect($data)->toHaveKeys(['lock_token', 'seat_id', 'showtime_id', 'status', 'expires_in']);
    });

    it('returns a non-empty UUID lock_token', function () {
        mockRedisLockSuccess();

        $showtime = Showtime::factory()->create();
        $seat     = Seat::factory()->forHall($showtime->hall)->create();
        SeatStatus::factory()->forShowtime($showtime)->forSeat($seat)->available()->create();

        $response = $this->withToken('customer-abc')
            ->postJson("/api/v1/showtimes/{$showtime->id}/seats/{$seat->id}/lock")
            ->assertStatus(201);

        expect($response->json('data.lock_token'))->toBeValidUuid();
    });

    it('returns status LOCKED in the response', function () {
        mockRedisLockSuccess();

        $showtime = Showtime::factory()->create();
        $seat     = Seat::factory()->forHall($showtime->hall)->create();
        SeatStatus::factory()->forShowtime($showtime)->forSeat($seat)->available()->create();

        $response = $this->withToken('customer-abc')
            ->postJson("/api/v1/showtimes/{$showtime->id}/seats/{$seat->id}/lock")
            ->assertStatus(201);

        expect($response->json('data.status'))->toBe('LOCKED');
    });

    it('returns expires_in of 120 seconds', function () {
        mockRedisLockSuccess();

        $showtime = Showtime::factory()->create();
        $seat     = Seat::factory()->forHall($showtime->hall)->create();
        SeatStatus::factory()->forShowtime($showtime)->forSeat($seat)->available()->create();

        $response = $this->withToken('customer-abc')
            ->postJson("/api/v1/showtimes/{$showtime->id}/seats/{$seat->id}/lock")
            ->assertStatus(201);

        expect($response->json('data.expires_in'))->toBe(120);
    });

    it('returns the correct seat_id and showtime_id in the response', function () {
        mockRedisLockSuccess();

        $showtime = Showtime::factory()->create();
        $seat     = Seat::factory()->forHall($showtime->hall)->create();
        SeatStatus::factory()->forShowtime($showtime)->forSeat($seat)->available()->create();

        $response = $this->withToken('customer-abc')
            ->postJson("/api/v1/showtimes/{$showtime->id}/seats/{$seat->id}/lock")
            ->assertStatus(201);

        expect($response->json('data.seat_id'))->toBe($seat->id);
        expect($response->json('data.showtime_id'))->toBe($showtime->id);
    });

    it('two different lock requests produce different lock_tokens (globally unique –)', function () {
        // Set up two SET NX calls — both succeed.
        Redis::shouldReceive('set')
            ->twice()
            ->withArgs(function ($key, $value, $nx, $px, $ttl) {
                return $nx === 'NX' && $px === 'PX' && $ttl === 120000;
            })
            ->andReturn('OK');
        Redis::shouldReceive('exists')->andReturn(0);
        Redis::shouldReceive('get')->andReturn(null);
        Redis::shouldReceive('del')->andReturn(1);

        $showtime = Showtime::factory()->create();
        $hall     = $showtime->hall;

        $seatA = Seat::factory()->forHall($hall)->atPosition('A', 1)->create();
        $seatB = Seat::factory()->forHall($hall)->atPosition('A', 2)->create();
        SeatStatus::factory()->forShowtime($showtime)->forSeat($seatA)->available()->create();
        SeatStatus::factory()->forShowtime($showtime)->forSeat($seatB)->available()->create();

        $tokenA = $this->withToken('customer-1')
            ->postJson("/api/v1/showtimes/{$showtime->id}/seats/{$seatA->id}/lock")
            ->assertStatus(201)
            ->json('data.lock_token');

        $tokenB = $this->withToken('customer-2')
            ->postJson("/api/v1/showtimes/{$showtime->id}/seats/{$seatB->id}/lock")
            ->assertStatus(201)
            ->json('data.lock_token');

        expect($tokenA)->not->toBe($tokenB);
    });
});

// ──────────────────────────────────────────────────────────────────────────────
// locking a LOCKED seat → 409 SEAT_ALREADY_LOCKED
// ──────────────────────────────────────────────────────────────────────────────

describe('POST lock – seat already LOCKED', function () {
    it('returns 409 SEAT_ALREADY_LOCKED when another customer holds the Redis lock', function () {
        mockRedisLockFailedAlreadyLocked();

        $showtime = Showtime::factory()->create();
        $seat     = Seat::factory()->forHall($showtime->hall)->create();
        SeatStatus::factory()->forShowtime($showtime)->forSeat($seat)->available()->create();

        $response = $this->withToken('customer-2')
            ->postJson("/api/v1/showtimes/{$showtime->id}/seats/{$seat->id}/lock")
            ->assertStatus(409);

        expect($response->json('error.code'))->toBe('SEAT_ALREADY_LOCKED');
        expect($response->json('error.category'))->toBe('conflict');
    });

    it('returns 409 SEAT_ALREADY_LOCKED when the DB status is LOCKED and no Redis key', function () {
        // SET NX fails; exists check returns 0; DB has LOCKED status.
        mockRedisLockFailedNoKey();

        $showtime = Showtime::factory()->create();
        $seat     = Seat::factory()->forHall($showtime->hall)->create();
        SeatStatus::factory()->forShowtime($showtime)->forSeat($seat)->locked()->create();

        $response = $this->withToken('customer-abc')
            ->postJson("/api/v1/showtimes/{$showtime->id}/seats/{$seat->id}/lock")
            ->assertStatus(409);

        expect($response->json('error.code'))->toBe('SEAT_ALREADY_LOCKED');
    });
});

// ──────────────────────────────────────────────────────────────────────────────
// locking a BOOKED seat → 409 SEAT_ALREADY_BOOKED
// ──────────────────────────────────────────────────────────────────────────────

describe('POST lock – seat already BOOKED', function () {
    it('returns 409 SEAT_ALREADY_BOOKED for a booked seat', function () {
        mockRedisLockFailedNoKey();

        $showtime = Showtime::factory()->create();
        $seat     = Seat::factory()->forHall($showtime->hall)->create();
        SeatStatus::factory()->forShowtime($showtime)->forSeat($seat)->booked()->create();

        $response = $this->withToken('customer-abc')
            ->postJson("/api/v1/showtimes/{$showtime->id}/seats/{$seat->id}/lock")
            ->assertStatus(409);

        expect($response->json('error.code'))->toBe('SEAT_ALREADY_BOOKED');
        expect($response->json('error.category'))->toBe('conflict');
    });

    it('leaves the seat BOOKED in the DB after a failed lock attempt', function () {
        mockRedisLockFailedNoKey();

        $showtime = Showtime::factory()->create();
        $seat     = Seat::factory()->forHall($showtime->hall)->create();
        SeatStatus::factory()->forShowtime($showtime)->forSeat($seat)->booked()->create();

        $this->withToken('customer-abc')
            ->postJson("/api/v1/showtimes/{$showtime->id}/seats/{$seat->id}/lock")
            ->assertStatus(409);

        // DB status is still BOOKED — the lock service must not mutate it.
        expect(
            SeatStatus::where('showtime_id', $showtime->id)
                ->where('seat_id', $seat->id)
                ->value('status')
        )->toBe(SeatStatusEnum::Booked);
    });
});

// ──────────────────────────────────────────────────────────────────────────────
// locking an UNAVAILABLE seat → 409 SEAT_UNAVAILABLE
// ──────────────────────────────────────────────────────────────────────────────

describe('POST lock – seat UNAVAILABLE', function () {
    it('returns 409 SEAT_UNAVAILABLE for an unavailable seat', function () {
        mockRedisLockFailedNoKey();

        $showtime = Showtime::factory()->create();
        $seat     = Seat::factory()->forHall($showtime->hall)->create();
        SeatStatus::factory()->forShowtime($showtime)->forSeat($seat)->unavailable()->create();

        $response = $this->withToken('customer-abc')
            ->postJson("/api/v1/showtimes/{$showtime->id}/seats/{$seat->id}/lock")
            ->assertStatus(409);

        expect($response->json('error.code'))->toBe('SEAT_UNAVAILABLE');
        expect($response->json('error.category'))->toBe('conflict');
    });

    it('leaves the seat UNAVAILABLE in the DB after a failed lock attempt', function () {
        mockRedisLockFailedNoKey();

        $showtime = Showtime::factory()->create();
        $seat     = Seat::factory()->forHall($showtime->hall)->create();
        SeatStatus::factory()->forShowtime($showtime)->forSeat($seat)->unavailable()->create();

        $this->withToken('customer-abc')
            ->postJson("/api/v1/showtimes/{$showtime->id}/seats/{$seat->id}/lock")
            ->assertStatus(409);

        expect(
            SeatStatus::where('showtime_id', $showtime->id)
                ->where('seat_id', $seat->id)
                ->value('status')
        )->toBe(SeatStatusEnum::Unavailable);
    });
});

// ──────────────────────────────────────────────────────────────────────────────
// Input validation – 404 / 422
// ──────────────────────────────────────────────────────────────────────────────

describe('POST lock – validation errors', function () {
    it('returns 422 for a malformed showtime UUID', function () {
        // No Redis calls expected — validation happens before Redis.
        $response = $this->withToken('customer-abc')
            ->postJson('/api/v1/showtimes/not-a-uuid/seats/' . Str::uuid() . '/lock')
            ->assertStatus(422);

        expect($response->json('error.category'))->toBe('validation');
        expect($response->json('error.code'))->toBe('VALIDATION_ERROR');
    });

    it('returns 422 for a malformed seat UUID', function () {
        $showtimeId = Str::uuid()->toString();

        $response = $this->withToken('customer-abc')
            ->postJson("/api/v1/showtimes/{$showtimeId}/seats/bad-seat-id/lock")
            ->assertStatus(422);

        expect($response->json('error.category'))->toBe('validation');
        expect($response->json('error.code'))->toBe('VALIDATION_ERROR');
    });

    it('returns 404 for a well-formed but non-existent showtime UUID', function () {
        $nonExistentShowtime = Str::uuid()->toString();
        $seatId              = Str::uuid()->toString();

        $response = $this->withToken('customer-abc')
            ->postJson("/api/v1/showtimes/{$nonExistentShowtime}/seats/{$seatId}/lock")
            ->assertStatus(404);

        expect($response->json('error.category'))->toBe('not_found');
    });

    it('returns the standard error envelope on conflict', function () {
        mockRedisLockFailedNoKey();

        $showtime = Showtime::factory()->create();
        $seat     = Seat::factory()->forHall($showtime->hall)->create();
        SeatStatus::factory()->forShowtime($showtime)->forSeat($seat)->booked()->create();

        $response = $this->withToken('customer-abc')
            ->postJson("/api/v1/showtimes/{$showtime->id}/seats/{$seat->id}/lock")
            ->assertStatus(409);

        expect($response->json('error'))->toHaveKeys(['code', 'category', 'message', 'details']);
    });

    it('returns no data key on conflict', function () {
        mockRedisLockFailedNoKey();

        $showtime = Showtime::factory()->create();
        $seat     = Seat::factory()->forHall($showtime->hall)->create();
        SeatStatus::factory()->forShowtime($showtime)->forSeat($seat)->booked()->create();

        $response = $this->withToken('customer-abc')
            ->postJson("/api/v1/showtimes/{$showtime->id}/seats/{$seat->id}/lock")
            ->assertStatus(409);

        expect($response->json('data'))->toBeNull();
    });
});

// ──────────────────────────────────────────────────────────────────────────────
// Redis value structure –
// ──────────────────────────────────────────────────────────────────────────────

describe('POST lock – Redis lock payload structure', function () {
    it('stores the correct customer_id and lock_token in the Redis value', function () {
        $capturedValue = null;

        Redis::shouldReceive('set')
            ->once()
            ->withArgs(function ($key, $value, $nx, $px, $ttl) use (&$capturedValue) {
                $capturedValue = $value;

                return $nx === 'NX' && $px === 'PX' && $ttl === 120000;
            })
            ->andReturn('OK');
        Redis::shouldReceive('exists')->andReturn(0);
        Redis::shouldReceive('get')->andReturn(null);
        Redis::shouldReceive('del')->andReturn(1);

        $showtime = Showtime::factory()->create();
        $seat     = Seat::factory()->forHall($showtime->hall)->create();
        SeatStatus::factory()->forShowtime($showtime)->forSeat($seat)->available()->create();

        $response = $this->withToken('my-bearer-token')
            ->postJson("/api/v1/showtimes/{$showtime->id}/seats/{$seat->id}/lock")
            ->assertStatus(201);

        $returnedToken = $response->json('data.lock_token');
        $payload       = json_decode($capturedValue, true);

        expect($payload)->toHaveKeys(['customer_id', 'lock_token']);
        expect($payload['lock_token'])->toBe($returnedToken);
        // customer_id should be the bearer token value we passed.
        expect($payload['customer_id'])->toBe('my-bearer-token');
    });

    it('uses NX and 120000ms TTL in the SET command', function () {
        Redis::shouldReceive('set')
            ->once()
            ->withArgs(function ($key, $value, $nx, $px, $ttl) {
                expect($nx)->toBe('NX');
                expect($px)->toBe('PX');
                expect($ttl)->toBe(120000);

                return true;
            })
            ->andReturn('OK');
        Redis::shouldReceive('exists')->andReturn(0);
        Redis::shouldReceive('get')->andReturn(null);
        Redis::shouldReceive('del')->andReturn(1);

        $showtime = Showtime::factory()->create();
        $seat     = Seat::factory()->forHall($showtime->hall)->create();
        SeatStatus::factory()->forShowtime($showtime)->forSeat($seat)->available()->create();

        $this->withToken('customer-abc')
            ->postJson("/api/v1/showtimes/{$showtime->id}/seats/{$seat->id}/lock")
            ->assertStatus(201);
    });
});
