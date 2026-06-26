<?php

/**
 * Task 13.2 – POST /api/v1/orders example tests.
 *
 * Validates:
 * the assembled order summary returns the showtime details:
 *           screen format, cinema name, location, date, selected seats,
 *           start time, and end time.
 * an order request with no ticket seats is rejected with a 422
 *           validation error and returns no order total.
 *
 * Seat ownership is enforced by LockService against live Redis locks.
 * These example tests bind a LockService double so the ownership gate is
 * deterministic and the focus stays on the order-summary contract.
 */

use App\Models\Cinema;
use App\Models\Hall;
use App\Models\Location;
use App\Models\Seat;
use App\Models\SeatStatus;
use App\Models\Showtime;
use App\Services\LockService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

// ──────────────────────────────────────────────────────────────────────────────
// Helpers
// ──────────────────────────────────────────────────────────────────────────────

/**
 * Bind a LockService double whose getLockPayload() reports every requested seat
 * as locked by the given customer, so the ownership gate passes.
 */
function fakeSeatsOwnedBy(string $customerId): void
{
    test()->mock(LockService::class, function ($mock) use ($customerId) {
        $mock->shouldReceive('getLockPayload')
            ->andReturnUsing(fn (string $showtimeId, string $seatId) => [
                'customer_id' => $customerId,
                'lock_token'  => (string) Str::uuid(),
                'showtime_id' => $showtimeId,
                'seat_id'     => $seatId,
            ]);
    });
}

/**
 * Build a full location → cinema → hall → showtime chain with the supplied
 * descriptive values, returning the persisted Showtime.
 */
function makeShowtime(string $locationName, string $cinemaName, string $screenFormat, Carbon $start, Carbon $end): Showtime
{
    $location = Location::factory()->create(['name' => $locationName]);
    $cinema   = Cinema::factory()->forLocation($location)->create(['name' => $cinemaName]);
    $hall     = Hall::factory()->forCinema($cinema)->create(['screen_format' => $screenFormat]);

    return Showtime::factory()->forHall($hall)->create([
        'start_time' => $start,
        'end_time'   => $end,
    ]);
}

// ──────────────────────────────────────────────────────────────────────────────
// showtime details in the order summary
// ──────────────────────────────────────────────────────────────────────────────

describe('POST /api/v1/orders – showtime details', function () {
    it('returns the full showtime details block for an assembled order', function () {
        fakeSeatsOwnedBy('customer-abc');

        $start = Carbon::parse('2025-06-15 18:30:00');
        $end   = (clone $start)->addMinutes(120);

        $showtime = makeShowtime('Lagos', 'Genesis Cinema Lekki', 'IMAX', $start, $end);
        $hall     = $showtime->hall;

        $seatA = Seat::factory()->forHall($hall)->atPosition('F', 4)->create();
        $seatB = Seat::factory()->forHall($hall)->atPosition('F', 5)->create();
        SeatStatus::factory()->forShowtime($showtime)->forSeat($seatA)->available()->create(['price' => '3500.00']);
        SeatStatus::factory()->forShowtime($showtime)->forSeat($seatB)->available()->create(['price' => '3500.00']);

        $response = $this->withToken('customer-abc')
            ->postJson('/api/v1/orders', [
                'showtime_id' => $showtime->id,
                'seat_ids'    => [$seatA->id, $seatB->id],
            ])
            ->assertStatus(201);

        $details = $response->json('data.showtime');

        expect($details)->toHaveKeys([
            'screen_format', 'cinema', 'location', 'date', 'seats', 'start_time', 'end_time',
        ]);
        expect($details['screen_format'])->toBe('IMAX');
        expect($details['cinema'])->toBe('Genesis Cinema Lekki');
        expect($details['location'])->toBe('Lagos');
        expect($details['date'])->toBe('2025-06-15');
        expect($details['start_time'])->toBe($start->toIso8601String());
        expect($details['end_time'])->toBe($end->toIso8601String());
    });

    it('lists exactly the selected seats in the showtime details', function () {
        fakeSeatsOwnedBy('customer-abc');

        $start = Carbon::parse('2025-07-01 14:00:00');
        $end   = (clone $start)->addMinutes(105);

        $showtime = makeShowtime('Abuja', 'Silverbird Cinema Central', 'Standard', $start, $end);
        $hall     = $showtime->hall;

        $seatA = Seat::factory()->forHall($hall)->atPosition('A', 1)->create();
        $seatB = Seat::factory()->forHall($hall)->atPosition('A', 2)->create();
        SeatStatus::factory()->forShowtime($showtime)->forSeat($seatA)->available()->create();
        SeatStatus::factory()->forShowtime($showtime)->forSeat($seatB)->available()->create();

        $response = $this->withToken('customer-abc')
            ->postJson('/api/v1/orders', [
                'showtime_id' => $showtime->id,
                'seat_ids'    => [$seatA->id, $seatB->id],
            ])
            ->assertStatus(201);

        $seats = $response->json('data.showtime.seats');

        expect($seats)->toHaveCount(2);

        $returnedSeatIds = array_column($seats, 'seat_id');
        expect($returnedSeatIds)->toEqualCanonicalizing([$seatA->id, $seatB->id]);

        // Each seat carries its row/column/label.
        $labels = array_column($seats, 'label');
        expect($labels)->toContain('A1')->toContain('A2');
    });
});

// ──────────────────────────────────────────────────────────────────────────────
// empty ticket-seat set is rejected with no order total
// ──────────────────────────────────────────────────────────────────────────────

describe('POST /api/v1/orders – empty seat set', function () {
    it('returns HTTP 422 when no ticket seats are selected', function () {
        $showtime = Showtime::factory()->create();

        $this->withToken('customer-abc')
            ->postJson('/api/v1/orders', [
                'showtime_id' => $showtime->id,
                'seat_ids'    => [],
            ])
            ->assertStatus(422);
    });

    it('returns the standard validation error envelope', function () {
        $showtime = Showtime::factory()->create();

        $response = $this->withToken('customer-abc')
            ->postJson('/api/v1/orders', [
                'showtime_id' => $showtime->id,
                'seat_ids'    => [],
            ])
            ->assertStatus(422);

        expect($response->json('error'))->toHaveKeys(['code', 'category', 'message', 'details']);
        expect($response->json('error.category'))->toBe('validation');
        expect($response->json('error.code'))->toBe('VALIDATION_ERROR');
    });

    it('returns no order total or pricing on the empty-seat rejection', function () {
        $showtime = Showtime::factory()->create();

        $response = $this->withToken('customer-abc')
            ->postJson('/api/v1/orders', [
                'showtime_id' => $showtime->id,
                'seat_ids'    => [],
            ])
            ->assertStatus(422);

        expect($response->json('data'))->toBeNull();
        expect($response->json('data.pricing.total'))->toBeNull();
    });

    it('also rejects a request that omits the seat_ids field entirely', function () {
        $showtime = Showtime::factory()->create();

        $response = $this->withToken('customer-abc')
            ->postJson('/api/v1/orders', [
                'showtime_id' => $showtime->id,
            ])
            ->assertStatus(422);

        expect($response->json('error.category'))->toBe('validation');
    });
});
