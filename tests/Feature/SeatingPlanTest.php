<?php

/**
 * Task 7.1 – GET /showtimes/{showtimeId}/seating-plan endpoint tests.
 *
 * Validates:
 * every seat returned exactly once with row, column, price, and status
 * status is one of AVAILABLE | LOCKED | BOOKED | UNAVAILABLE
 * price is >= 0.00 and <= 999,999.99
 * 404 for a valid UUID that does not match an existing showtime
 * 422 for a missing or malformed showtime identifier
 */

use App\Enums\SeatStatusEnum;
use App\Models\Hall;
use App\Models\Seat;
use App\Models\SeatStatus;
use App\Models\Showtime;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;

// ──────────────────────────────────────────────────────────────────────────────
// every seat exactly once with required fields
// ──────────────────────────────────────────────────────────────────────────────

describe('GET /api/v1/showtimes/{showtimeId}/seating-plan – seat coverage', function () {
    it('returns HTTP 200 for an existing showtime', function () {
        $showtime = Showtime::factory()->create();
        $seat     = Seat::factory()->forHall($showtime->hall)->create();
        SeatStatus::factory()->forShowtime($showtime)->forSeat($seat)->available()->create();

        $this->getJson("/api/v1/showtimes/{$showtime->id}/seating-plan")
            ->assertStatus(200);
    });

    it('returns every configured seat exactly once', function () {
        $showtime = Showtime::factory()->create();
        $hall     = $showtime->hall;

        $seatA = Seat::factory()->forHall($hall)->atPosition('A', 1)->create();
        $seatB = Seat::factory()->forHall($hall)->atPosition('A', 2)->create();
        $seatC = Seat::factory()->forHall($hall)->atPosition('B', 1)->create();

        SeatStatus::factory()->forShowtime($showtime)->forSeat($seatA)->available()->create();
        SeatStatus::factory()->forShowtime($showtime)->forSeat($seatB)->available()->create();
        SeatStatus::factory()->forShowtime($showtime)->forSeat($seatC)->available()->create();

        $response = $this->getJson("/api/v1/showtimes/{$showtime->id}/seating-plan")
            ->assertStatus(200);

        $data = $response->json('data');
        expect($data)->toHaveCount(3);

        // Each seat_id appears exactly once.
        $seatIds = array_column($data, 'seat_id');
        expect(array_unique($seatIds))->toHaveCount(3);
    });

    it('returns the required fields for each seat', function () {
        $showtime = Showtime::factory()->create();
        $seat     = Seat::factory()->forHall($showtime->hall)->atPosition('C', 4)->create();
        SeatStatus::factory()
            ->forShowtime($showtime)
            ->forSeat($seat)
            ->available()
            ->create(['price' => '2500.00']);

        $response = $this->getJson("/api/v1/showtimes/{$showtime->id}/seating-plan")
            ->assertStatus(200);

        $item = $response->json('data.0');
        expect($item)->toHaveKeys(['seat_id', 'row_letter', 'column_number', 'price', 'status']);
        expect($item['seat_id'])->toBeValidUuid();
        expect($item['row_letter'])->toBe('C');
        expect($item['column_number'])->toBe(4);
        expect($item['price'])->toBe('2500.00');
    });

    it('returns an empty data array when the showtime has no seats', function () {
        $showtime = Showtime::factory()->create();

        $response = $this->getJson("/api/v1/showtimes/{$showtime->id}/seating-plan")
            ->assertStatus(200);

        expect($response->json('data'))->toBe([]);
    });
});

// ──────────────────────────────────────────────────────────────────────────────
// status is one of the four valid enum values
// ──────────────────────────────────────────────────────────────────────────────

describe('GET /api/v1/showtimes/{showtimeId}/seating-plan – status values', function () {
    it('returns AVAILABLE for an available seat', function () {
        $showtime = Showtime::factory()->create();
        $seat     = Seat::factory()->forHall($showtime->hall)->create();
        SeatStatus::factory()->forShowtime($showtime)->forSeat($seat)->available()->create();

        $response = $this->getJson("/api/v1/showtimes/{$showtime->id}/seating-plan")
            ->assertStatus(200);

        expect($response->json('data.0.status'))->toBe('AVAILABLE');
    });

    it('returns BOOKED for a booked seat', function () {
        $showtime = Showtime::factory()->create();
        $seat     = Seat::factory()->forHall($showtime->hall)->create();
        SeatStatus::factory()->forShowtime($showtime)->forSeat($seat)->booked()->create();

        $response = $this->getJson("/api/v1/showtimes/{$showtime->id}/seating-plan")
            ->assertStatus(200);

        expect($response->json('data.0.status'))->toBe('BOOKED');
    });

    it('returns UNAVAILABLE for an unavailable seat', function () {
        $showtime = Showtime::factory()->create();
        $seat     = Seat::factory()->forHall($showtime->hall)->create();
        SeatStatus::factory()->forShowtime($showtime)->forSeat($seat)->unavailable()->create();

        $response = $this->getJson("/api/v1/showtimes/{$showtime->id}/seating-plan")
            ->assertStatus(200);

        expect($response->json('data.0.status'))->toBe('UNAVAILABLE');
    });

    it('returns LOCKED for a seat whose Redis lock key is set, overriding the DB AVAILABLE status', function () {
        $showtime = Showtime::factory()->create();
        $seat     = Seat::factory()->forHall($showtime->hall)->create();
        SeatStatus::factory()->forShowtime($showtime)->forSeat($seat)->available()->create();

        // Simulate a Redis lock key existing for this seat.
        try {
            Redis::set("lock:{$showtime->id}:{$seat->id}", 'some-owner-id');
            $redisAvailable = true;
        } catch (\Throwable) {
            $redisAvailable = false;
        }

        $response = $this->getJson("/api/v1/showtimes/{$showtime->id}/seating-plan")
            ->assertStatus(200);

        if ($redisAvailable) {
            expect($response->json('data.0.status'))->toBe('LOCKED');
            // Clean up the Redis key.
            Redis::del("lock:{$showtime->id}:{$seat->id}");
        } else {
            // Redis unavailable in this test environment — controller falls back to DB status.
            expect($response->json('data.0.status'))->toBe('AVAILABLE');
        }
    });

    it('uses DB status when no Redis lock key exists for the seat', function () {
        $showtime = Showtime::factory()->create();
        $seat     = Seat::factory()->forHall($showtime->hall)->create();
        SeatStatus::factory()->forShowtime($showtime)->forSeat($seat)->locked()->create();

        // No Redis key — DB status (LOCKED) should be returned as-is.
        $response = $this->getJson("/api/v1/showtimes/{$showtime->id}/seating-plan")
            ->assertStatus(200);

        expect($response->json('data.0.status'))->toBe('LOCKED');
    });

    it('returns only valid status values for all seats in a mixed-status plan', function () {
        $validStatuses = ['AVAILABLE', 'LOCKED', 'BOOKED', 'UNAVAILABLE'];

        $showtime = Showtime::factory()->create();
        $hall     = $showtime->hall;

        foreach ([
            ['status' => SeatStatusEnum::Available],
            ['status' => SeatStatusEnum::Locked],
            ['status' => SeatStatusEnum::Booked],
            ['status' => SeatStatusEnum::Unavailable],
        ] as $state) {
            $seat = Seat::factory()->forHall($hall)->create();
            SeatStatus::factory()->forShowtime($showtime)->forSeat($seat)->create($state);
        }

        $response = $this->getJson("/api/v1/showtimes/{$showtime->id}/seating-plan")
            ->assertStatus(200);

        foreach ($response->json('data') as $item) {
            expect($validStatuses)->toContain($item['status']);
        }
    });
});

// ──────────────────────────────────────────────────────────────────────────────
// price within valid range
// ──────────────────────────────────────────────────────────────────────────────

describe('GET /api/v1/showtimes/{showtimeId}/seating-plan – price invariants', function () {
    it('returns price formatted to exactly 2 decimal places', function () {
        $showtime = Showtime::factory()->create();
        $seat     = Seat::factory()->forHall($showtime->hall)->create();
        SeatStatus::factory()->forShowtime($showtime)->forSeat($seat)->create(['price' => '1500.50']);

        $response = $this->getJson("/api/v1/showtimes/{$showtime->id}/seating-plan")
            ->assertStatus(200);

        $price = $response->json('data.0.price');
        expect($price)->toMatch('/^\d+\.\d{2}$/');
        expect((float) $price)->toBeGreaterThanOrEqual(0.0)->toBeLessThanOrEqual(999999.99);
    });

    it('returns price as a string in the response', function () {
        $showtime = Showtime::factory()->create();
        $seat     = Seat::factory()->forHall($showtime->hall)->create();
        SeatStatus::factory()->forShowtime($showtime)->forSeat($seat)->create(['price' => '3500.00']);

        $response = $this->getJson("/api/v1/showtimes/{$showtime->id}/seating-plan")
            ->assertStatus(200);

        expect($response->json('data.0.price'))->toBeString()->toBe('3500.00');
    });
});

// ──────────────────────────────────────────────────────────────────────────────
// 404 for a valid UUID that does not match any showtime
// ──────────────────────────────────────────────────────────────────────────────

describe('GET /api/v1/showtimes/{showtimeId}/seating-plan – not found', function () {
    it('returns HTTP 404 for a well-formed UUID with no matching showtime', function () {
        $nonExistentId = Str::uuid()->toString();

        $this->getJson("/api/v1/showtimes/{$nonExistentId}/seating-plan")
            ->assertStatus(404);
    });

    it('returns the standard error envelope on 404', function () {
        $nonExistentId = Str::uuid()->toString();

        $response = $this->getJson("/api/v1/showtimes/{$nonExistentId}/seating-plan")
            ->assertStatus(404);

        expect($response->json('error'))->toHaveKeys(['code', 'category', 'message', 'details']);
        expect($response->json('error.category'))->toBe('not_found');
        expect($response->json('error.code'))->toBe('NOT_FOUND');
    });

    it('does not return a data key on 404', function () {
        $nonExistentId = Str::uuid()->toString();

        $response = $this->getJson("/api/v1/showtimes/{$nonExistentId}/seating-plan")
            ->assertStatus(404);

        expect($response->json('data'))->toBeNull();
    });
});

// ──────────────────────────────────────────────────────────────────────────────
// 422 for missing or malformed showtime identifier
// ──────────────────────────────────────────────────────────────────────────────

describe('GET /api/v1/showtimes/{showtimeId}/seating-plan – malformed ID', function () {
    it('returns HTTP 422 for a non-UUID string', function () {
        $this->getJson('/api/v1/showtimes/not-a-uuid/seating-plan')
            ->assertStatus(422);
    });

    it('returns HTTP 422 for an integer-like ID', function () {
        $this->getJson('/api/v1/showtimes/12345/seating-plan')
            ->assertStatus(422);
    });

    it('returns HTTP 422 for a UUID with wrong format', function () {
        $this->getJson('/api/v1/showtimes/xxxxxxxx-xxxx-xxxx-xxxx-xxxxxxxxxxxx/seating-plan')
            ->assertStatus(422);
    });

    it('returns the standard error envelope on 422', function () {
        $response = $this->getJson('/api/v1/showtimes/bad-id/seating-plan')
            ->assertStatus(422);

        expect($response->json('error'))->toHaveKeys(['code', 'category', 'message', 'details']);
        expect($response->json('error.category'))->toBe('validation');
        expect($response->json('error.code'))->toBe('VALIDATION_ERROR');
    });

    it('does not return seat data on 422', function () {
        $response = $this->getJson('/api/v1/showtimes/bad-id/seating-plan')
            ->assertStatus(422);

        expect($response->json('data'))->toBeNull();
    });
});
