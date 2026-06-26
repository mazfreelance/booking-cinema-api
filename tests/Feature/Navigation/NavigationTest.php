<?php

/**
 * Task 6.2 – Example tests for empty result sets and not-found responses.
 *
 * Validates:
 * empty result set with success response when no records match
 * 404 when a supplied identifier does not exist
 */

use App\Models\Cinema;
use App\Models\Hall;
use App\Models\Location;
use App\Models\Movie;
use App\Models\Showtime;

// ──────────────────────────────────────────────────────────────────────────────
// Empty result sets return HTTP 200 with an empty array
// ──────────────────────────────────────────────────────────────────────────────

describe('GET /api/v1/locations/{locationId}/cinemas – empty result', function () {
    it('returns HTTP 200 with an empty data array when the location exists but has no cinemas', function () {
        $location = Location::factory()->create();

        $response = $this->getJson("/api/v1/locations/{$location->id}/cinemas");

        $response->assertStatus(200);
        expect($response->json('data'))->toBe([]);
    });
});

describe('GET /api/v1/showtimes – empty result', function () {
    it('returns HTTP 200 with an empty data array when no showtimes match the given movie/hall/date', function () {
        $movie = Movie::factory()->create();
        $hall  = Hall::factory()->create();

        $response = $this->getJson("/api/v1/showtimes?movieId={$movie->id}&hallId={$hall->id}&date=2099-01-01");

        $response->assertStatus(200);
        expect($response->json('data'))->toBe([]);
    });
});

// ──────────────────────────────────────────────────────────────────────────────
// Not-found responses (404) for non-existent identifiers
// ──────────────────────────────────────────────────────────────────────────────

describe('GET /api/v1/cinemas/{cinemaId}/halls – not found', function () {
    it('returns HTTP 404 when the cinemaId does not exist', function () {
        $nonExistentId = '00000000-0000-0000-0000-000000000000';

        $response = $this->getJson("/api/v1/cinemas/{$nonExistentId}/halls");

        $response->assertStatus(404);
        expect($response->json('error.category'))->toBe('not_found');
    });
});

describe('GET /api/v1/locations/{locationId}/cinemas – not found', function () {
    it('returns HTTP 404 when the locationId does not exist', function () {
        $nonExistentId = '00000000-0000-0000-0000-000000000000';

        $response = $this->getJson("/api/v1/locations/{$nonExistentId}/cinemas");

        $response->assertStatus(404);
        expect($response->json('error.category'))->toBe('not_found');
    });
});

describe('GET /api/v1/showtimes – not found', function () {
    it('returns HTTP 404 when the movieId does not exist', function () {
        $hall            = Hall::factory()->create();
        $nonExistentUuid = '00000000-0000-0000-0000-000000000000';

        $response = $this->getJson("/api/v1/showtimes?movieId={$nonExistentUuid}&hallId={$hall->id}&date=2025-01-01");

        $response->assertStatus(404);
        expect($response->json('error.category'))->toBe('not_found');
    });

    it('returns HTTP 404 when the hallId does not exist', function () {
        $movie           = Movie::factory()->create();
        $nonExistentUuid = '00000000-0000-0000-0000-000000000000';

        $response = $this->getJson("/api/v1/showtimes?movieId={$movie->id}&hallId={$nonExistentUuid}&date=2025-01-01");

        $response->assertStatus(404);
        expect($response->json('error.category'))->toBe('not_found');
    });
});

// ──────────────────────────────────────────────────────────────────────────────
// Cinemas endpoint returns id and name for existing records
// ──────────────────────────────────────────────────────────────────────────────

describe('GET /api/v1/locations/{locationId}/cinemas – success', function () {
    it('returns the cinemas for the given location with id and name', function () {
        $location = Location::factory()->create();
        $cinema   = Cinema::factory()->forLocation($location)->create();

        $response = $this->getJson("/api/v1/locations/{$location->id}/cinemas");

        $response->assertStatus(200);

        $data = $response->json('data');
        expect($data)->toHaveCount(1);
        expect($data[0]['id'])->toBe($cinema->id);
        expect($data[0]['name'])->toBe($cinema->name);
    });
});

// ──────────────────────────────────────────────────────────────────────────────
// Halls endpoint returns name, screen_format, and price_range
// ──────────────────────────────────────────────────────────────────────────────

describe('GET /api/v1/cinemas/{cinemaId}/halls – success', function () {
    it('returns hall fields including price_range for existing cinema', function () {
        $cinema = Cinema::factory()->create();
        $hall   = Hall::factory()->forCinema($cinema)->create();

        \App\Models\Seat::factory()->forHall($hall)->create(['base_price' => '2000.00']);
        \App\Models\Seat::factory()->forHall($hall)->create(['base_price' => '5000.00']);

        $response = $this->getJson("/api/v1/cinemas/{$cinema->id}/halls");

        $response->assertStatus(200);

        $data = $response->json('data');
        expect($data)->toHaveCount(1);
        expect($data[0])->toHaveKeys(['id', 'name', 'screen_format', 'price_range']);
        expect($data[0]['price_range'])->toHaveKeys(['min', 'max']);
        expect((float) $data[0]['price_range']['min'])->toBe(2000.0);
        expect((float) $data[0]['price_range']['max'])->toBe(5000.0);
    });
});

// ──────────────────────────────────────────────────────────────────────────────
// Showtimes endpoint returns showtime_id, start_time, ticket_price
// ──────────────────────────────────────────────────────────────────────────────

describe('GET /api/v1/showtimes – success', function () {
    it('returns matching showtimes with required fields', function () {
        $movie    = Movie::factory()->create();
        $hall     = Hall::factory()->create();
        $showtime = Showtime::factory()->forMovie($movie)->forHall($hall)->create([
            'start_time'   => '2099-06-15 14:00:00',
            'ticket_price' => '3500.00',
        ]);

        $response = $this->getJson("/api/v1/showtimes?movieId={$movie->id}&hallId={$hall->id}&date=2099-06-15");

        $response->assertStatus(200);

        $data = $response->json('data');
        expect($data)->toHaveCount(1);
        expect($data[0])->toHaveKeys(['showtime_id', 'start_time', 'ticket_price']);
        expect($data[0]['showtime_id'])->toBe($showtime->id);
        expect($data[0]['ticket_price'])->toBe('3500.00');
    });
});
