<?php

/**
 * Task 2.4 – DB constraint unit tests.
 *
 * Validates the four unique constraints mandated by the requirements:
 * - seat_status (showtime_id, seat_id) composite unique
 * - bookings.booking_reference unique
 * - bookings.order_id unique
 *   - promo_codes.code unique
 *
 * Strategy: insert a valid first row, then attempt an identical second insert
 * and assert that the database raises an integrity / unique-constraint violation.
 *
 * Uses SQLite :memory: via phpunit.xml and RefreshDatabase (applied to Feature/
 * in Pest.php), so no external DB is required.
 */

use App\Models\Booking;
use App\Models\Cinema;
use App\Models\Hall;
use App\Models\Location;
use App\Models\Movie;
use App\Models\Order;
use App\Models\PromoCode;
use App\Models\Seat;
use App\Models\SeatStatus;
use App\Models\Showtime;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;

// ──────────────────────────────────────────────────────────────────────────────
// Helper: build the minimal FK chain required to create a Showtime
// ──────────────────────────────────────────────────────────────────────────────

/**
 * Creates and persists the prerequisite hierarchy:
 *   Location → Cinema → Hall → Movie → Showtime → Seat
 *
 * Returns a tuple [$showtime, $seat] ready for use in seat_status rows.
 */
function makeShowtimeWithSeat(): array
{
    $location = Location::create(['name' => 'Test City ' . Str::random(4)]);

    $cinema = Cinema::create([
        'location_id' => $location->id,
        'name'        => 'Test Cinema ' . Str::random(4),
    ]);

    $hall = Hall::create([
        'cinema_id'     => $cinema->id,
        'name'          => 'Hall A',
        'screen_format' => 'IMAX',
    ]);

    $movie = Movie::create([
        'title'            => 'Test Movie ' . Str::random(4),
        'genres'           => ['Drama'],
        'release_date'     => '2024-01-01',
        'age_rating'       => 'PG',
        'duration_minutes' => 120,
        'aggregate_rating' => 4.5,
        'review_count'     => 0,
        'trailer_ref'      => 'https://example.com/trailer',
        'synopsis'         => 'A test movie.',
        'cast'             => ['Actor One'],
        'director'         => 'Director One',
        'writers'          => ['Writer One'],
        'category'         => 'New Releases',
        'poster_ref'       => 'https://example.com/poster.jpg',
    ]);

    $showtime = Showtime::create([
        'movie_id'     => $movie->id,
        'hall_id'      => $hall->id,
        'start_time'   => now()->addDays(1),
        'end_time'     => now()->addDays(1)->addHours(2),
        'ticket_price' => 1500.00,
    ]);

    $seat = Seat::create([
        'hall_id'       => $hall->id,
        'row_letter'    => 'A',
        'column_number' => 1,
        'base_price'    => 1500.00,
    ]);

    return [$showtime, $seat];
}

/**
 * Creates and persists the minimal record chain needed for an Order.
 * Returns a persisted Order model.
 */
function makeOrder(): Order
{
    [$showtime] = makeShowtimeWithSeat();

    return Order::create([
        'showtime_id'     => $showtime->id,
        'customer_id'     => Str::uuid(),
        'service_charge'  => 0.00,
        'discount_amount' => 0.00,
        'total'           => 1500.00,
        'status'          => 'PENDING',
    ]);
}

// ──────────────────────────────────────────────────────────────────────────────
// seat_status (showtime_id, seat_id) composite unique constraint
// ──────────────────────────────────────────────────────────────────────────────

describe(' seat_status composite unique constraint (showtime_id, seat_id)', function () {
    it('allows inserting a seat_status row when the (showtime_id, seat_id) pair is unique', function () {
        [$showtime, $seat] = makeShowtimeWithSeat();

        $status = SeatStatus::create([
            'showtime_id' => $showtime->id,
            'seat_id'     => $seat->id,
            'status'      => 'AVAILABLE',
            'price'       => 1500.00,
        ]);

        expect($status->exists)->toBeTrue();
    });

    it('throws a unique-constraint violation when a duplicate (showtime_id, seat_id) pair is inserted', function () {
        [$showtime, $seat] = makeShowtimeWithSeat();

        // First insert – must succeed.
        SeatStatus::create([
            'showtime_id' => $showtime->id,
            'seat_id'     => $seat->id,
            'status'      => 'AVAILABLE',
            'price'       => 1500.00,
        ]);

        // Second insert with the same composite key – must be rejected.
        SeatStatus::create([
            'showtime_id' => $showtime->id,
            'seat_id'     => $seat->id,
            'status'      => 'LOCKED',
            'price'       => 1500.00,
        ]);
    })->throws(UniqueConstraintViolationException::class);

    it('allows two seat_status rows for the same seat_id but different showtime_ids', function () {
        // Same seat, two different showtimes – not a duplicate.
        [$showtime1, $seat] = makeShowtimeWithSeat();

        // Build a second showtime in the same hall, different time.
        $showtime2 = Showtime::create([
            'movie_id'     => $showtime1->movie_id,
            'hall_id'      => $showtime1->hall_id,
            'start_time'   => now()->addDays(2),
            'end_time'     => now()->addDays(2)->addHours(2),
            'ticket_price' => 1500.00,
        ]);

        SeatStatus::create([
            'showtime_id' => $showtime1->id,
            'seat_id'     => $seat->id,
            'status'      => 'AVAILABLE',
            'price'       => 1500.00,
        ]);

        $second = SeatStatus::create([
            'showtime_id' => $showtime2->id,
            'seat_id'     => $seat->id,
            'status'      => 'AVAILABLE',
            'price'       => 1500.00,
        ]);

        expect($second->exists)->toBeTrue();
    });

    it('allows two seat_status rows for the same showtime_id but different seat_ids', function () {
        [$showtime, $seat1] = makeShowtimeWithSeat();

        // A second seat in the same hall.
        $seat2 = Seat::create([
            'hall_id'       => $showtime->hall_id,
            'row_letter'    => 'B',
            'column_number' => 1,
            'base_price'    => 1500.00,
        ]);

        SeatStatus::create([
            'showtime_id' => $showtime->id,
            'seat_id'     => $seat1->id,
            'status'      => 'AVAILABLE',
            'price'       => 1500.00,
        ]);

        $second = SeatStatus::create([
            'showtime_id' => $showtime->id,
            'seat_id'     => $seat2->id,
            'status'      => 'AVAILABLE',
            'price'       => 1500.00,
        ]);

        expect($second->exists)->toBeTrue();
    });
});

// ──────────────────────────────────────────────────────────────────────────────
// bookings.order_id unique constraint
// ──────────────────────────────────────────────────────────────────────────────

describe(' bookings.order_id unique constraint', function () {
    it('allows creating a booking for an order', function () {
        $order = makeOrder();

        $booking = Booking::create([
            'order_id'          => $order->id,
            'booking_reference' => 'REF-' . Str::upper(Str::random(8)),
            'total_paid'        => 1500.00,
            'email_recorded'    => false,
            'created_at'        => now(),
        ]);

        expect($booking->exists)->toBeTrue();
    });

    it('throws a unique-constraint violation when a second booking is created for the same order_id', function () {
        $order = makeOrder();

        // First booking – must succeed.
        Booking::create([
            'order_id'          => $order->id,
            'booking_reference' => 'REF-' . Str::upper(Str::random(8)),
            'total_paid'        => 1500.00,
            'email_recorded'    => false,
            'created_at'        => now(),
        ]);

        // Second booking for the same order – must be rejected.
        Booking::create([
            'order_id'          => $order->id,
            'booking_reference' => 'REF-' . Str::upper(Str::random(8)),
            'total_paid'        => 1500.00,
            'email_recorded'    => false,
            'created_at'        => now(),
        ]);
    })->throws(UniqueConstraintViolationException::class);

    it('allows two bookings with different order_ids', function () {
        $order1 = makeOrder();
        $order2 = makeOrder();

        Booking::create([
            'order_id'          => $order1->id,
            'booking_reference' => 'REF-' . Str::upper(Str::random(8)),
            'total_paid'        => 1500.00,
            'email_recorded'    => false,
            'created_at'        => now(),
        ]);

        $second = Booking::create([
            'order_id'          => $order2->id,
            'booking_reference' => 'REF-' . Str::upper(Str::random(8)),
            'total_paid'        => 1500.00,
            'email_recorded'    => false,
            'created_at'        => now(),
        ]);

        expect($second->exists)->toBeTrue();
    });
});

// ──────────────────────────────────────────────────────────────────────────────
// bookings.booking_reference unique constraint
// ──────────────────────────────────────────────────────────────────────────────

describe(' bookings.booking_reference unique constraint', function () {
    it('throws a unique-constraint violation when two bookings share the same booking_reference', function () {
        $sharedRef = 'REF-DUPLICATE-001';

        $order1 = makeOrder();
        $order2 = makeOrder();

        // First booking – must succeed.
        Booking::create([
            'order_id'          => $order1->id,
            'booking_reference' => $sharedRef,
            'total_paid'        => 1500.00,
            'email_recorded'    => false,
            'created_at'        => now(),
        ]);

        // Second booking with the same reference – must be rejected.
        Booking::create([
            'order_id'          => $order2->id,
            'booking_reference' => $sharedRef,
            'total_paid'        => 2000.00,
            'email_recorded'    => false,
            'created_at'        => now(),
        ]);
    })->throws(UniqueConstraintViolationException::class);

    it('allows two bookings with distinct booking_references', function () {
        $order1 = makeOrder();
        $order2 = makeOrder();

        Booking::create([
            'order_id'          => $order1->id,
            'booking_reference' => 'REF-UNIQUE-AAA',
            'total_paid'        => 1500.00,
            'email_recorded'    => false,
            'created_at'        => now(),
        ]);

        $second = Booking::create([
            'order_id'          => $order2->id,
            'booking_reference' => 'REF-UNIQUE-BBB',
            'total_paid'        => 2000.00,
            'email_recorded'    => false,
            'created_at'        => now(),
        ]);

        expect($second->exists)->toBeTrue();
    });
});

// ──────────────────────────────────────────────────────────────────────────────
// promo_codes.code unique constraint
// ──────────────────────────────────────────────────────────────────────────────

describe('promo_codes.code unique constraint', function () {
    it('allows creating a promo code with a unique code', function () {
        $promo = PromoCode::create([
            'code'            => 'SUMMER2024',
            'discount_amount' => 500.00,
            'active'          => true,
        ]);

        expect($promo->exists)->toBeTrue();
    });

    it('throws a unique-constraint violation when a duplicate promo code is inserted', function () {
        $code = 'DUPLICATE10';

        PromoCode::create([
            'code'            => $code,
            'discount_amount' => 200.00,
            'active'          => true,
        ]);

        // Second promo with the same code – must be rejected.
        PromoCode::create([
            'code'            => $code,
            'discount_amount' => 300.00,
            'active'          => false,
        ]);
    })->throws(UniqueConstraintViolationException::class);

    it('allows two promo codes with different codes', function () {
        PromoCode::create([
            'code'            => 'CODE-AAA',
            'discount_amount' => 100.00,
            'active'          => true,
        ]);

        $second = PromoCode::create([
            'code'            => 'CODE-BBB',
            'discount_amount' => 150.00,
            'active'          => true,
        ]);

        expect($second->exists)->toBeTrue();
    });
});
