<?php

/**
 * Task 3.3 – GET /movies/{movieId} detail endpoint tests.
 *
 * Validates:
 * full detail shape: all required fields present with correct types
 * 404 for a well-formed UUID that does not exist; no data mutation
 * 422 for missing or malformed movieId
 */

use App\Models\Movie;
use Illuminate\Support\Str;

// ──────────────────────────────────────────────────────────────────────────────
// full movie detail shape
// ──────────────────────────────────────────────────────────────────────────────

describe('GET /api/v1/movies/{movieId} – detail shape', function () {
    it('returns HTTP 200 for an existing movie', function () {
        $movie = Movie::factory()->create();

        $this->getJson("/api/v1/movies/{$movie->id}")->assertStatus(200);
    });

    it('returns all required detail fields', function () {
        $movie = Movie::factory()->create();

        $response = $this->getJson("/api/v1/movies/{$movie->id}")->assertStatus(200);

        $data = $response->json('data');

        expect($data)->toHaveKeys([
            'id',
            'title',
            'genres',
            'release_date',
            'age_rating',
            'duration_minutes',
            'aggregate_rating',
            'review_count',
            'trailer_ref',
            'synopsis',
            'cast',
            'director',
            'writers',
        ]);
    });

    it('returns correct field types', function () {
        $movie = Movie::factory()->create();

        $response = $this->getJson("/api/v1/movies/{$movie->id}")->assertStatus(200);
        $data = $response->json('data');

        expect($data['id'])->toBeString()->toBeValidUuid();
        expect($data['title'])->toBeString()->not->toBeEmpty();
        expect($data['genres'])->toBeArray();
        expect($data['release_date'])->toBeString()
            ->toMatch('/^\d{4}-\d{2}-\d{2}$/');
        expect($data['age_rating'])->toBeString()->not->toBeEmpty();
        expect($data['duration_minutes'])->toBeInt()->toBeGreaterThan(0);
        expect((float) $data['aggregate_rating'])->toBeFloat()
            ->toBeGreaterThanOrEqual(0.0)
            ->toBeLessThanOrEqual(5.0);
        expect($data['review_count'])->toBeInt()->toBeGreaterThanOrEqual(0);
        expect($data['trailer_ref'])->toBeString()->not->toBeEmpty();
        expect($data['synopsis'])->toBeString();
        expect($data['cast'])->toBeArray();
        expect($data['director'])->toBeString()->not->toBeEmpty();
        expect($data['writers'])->toBeArray();
    });

    it('returns correct values matching the stored movie', function () {
        $movie = Movie::factory()->create([
            'title'            => 'The Grand Illusion',
            'age_rating'       => 'PG-13',
            'duration_minutes' => 114,
            'director'         => 'Jean Renoir',
        ]);

        $response = $this->getJson("/api/v1/movies/{$movie->id}")->assertStatus(200);
        $data = $response->json('data');

        expect($data['id'])->toBe($movie->id);
        expect($data['title'])->toBe('The Grand Illusion');
        expect($data['age_rating'])->toBe('PG-13');
        expect($data['duration_minutes'])->toBe(114);
        expect($data['director'])->toBe('Jean Renoir');
    });

    it('returns genres, cast, and writers as arrays', function () {
        $movie = Movie::factory()->create([
            'genres'  => ['Drama', 'War'],
            'cast'    => ['Jean Gabin', 'Marcel Dalio'],
            'writers' => ['Jean Renoir', 'Charles Spaak'],
        ]);

        $response = $this->getJson("/api/v1/movies/{$movie->id}")->assertStatus(200);
        $data = $response->json('data');

        expect($data['genres'])->toBe(['Drama', 'War']);
        expect($data['cast'])->toBe(['Jean Gabin', 'Marcel Dalio']);
        expect($data['writers'])->toBe(['Jean Renoir', 'Charles Spaak']);
    });

    it('returns aggregate_rating as a float in range 0.0–5.0', function () {
        $movie = Movie::factory()->create(['aggregate_rating' => 4.3]);

        $response = $this->getJson("/api/v1/movies/{$movie->id}")->assertStatus(200);

        expect((float) $response->json('data.aggregate_rating'))
            ->toBe(4.3)
            ->toBeGreaterThanOrEqual(0.0)
            ->toBeLessThanOrEqual(5.0);
    });
});

// ──────────────────────────────────────────────────────────────────────────────
// 404 for a well-formed UUID that does not exist; no mutation
// ──────────────────────────────────────────────────────────────────────────────

describe('GET /api/v1/movies/{movieId} – not found', function () {
    it('returns 404 for a well-formed UUID with no matching movie', function () {
        $nonExistentId = Str::uuid()->toString();

        $this->getJson("/api/v1/movies/{$nonExistentId}")->assertStatus(404);
    });

    it('returns the correct error envelope on 404', function () {
        $nonExistentId = Str::uuid()->toString();

        $response = $this->getJson("/api/v1/movies/{$nonExistentId}")->assertStatus(404);

        expect($response->json('error'))->toHaveKeys(['code', 'category', 'message', 'details']);
        expect($response->json('error.category'))->toBe('not_found');
        expect($response->json('error.code'))->toBe('NOT_FOUND');
    });

    it('does not mutate the movie count when a 404 is returned', function () {
        Movie::factory()->count(3)->create();
        $countBefore = Movie::count();

        $nonExistentId = Str::uuid()->toString();
        $this->getJson("/api/v1/movies/{$nonExistentId}")->assertStatus(404);

        expect(Movie::count())->toBe($countBefore);
    });

    it('does not return a data key on 404', function () {
        $nonExistentId = Str::uuid()->toString();

        $response = $this->getJson("/api/v1/movies/{$nonExistentId}")->assertStatus(404);

        expect($response->json('data'))->toBeNull();
    });
});

// ──────────────────────────────────────────────────────────────────────────────
// 422 for malformed or missing movieId
// ──────────────────────────────────────────────────────────────────────────────

describe('GET /api/v1/movies/{movieId} – malformed ID', function () {
    it('returns 422 for a non-UUID string', function () {
        $this->getJson('/api/v1/movies/not-a-uuid')->assertStatus(422);
    });

    it('returns 422 for an integer-like ID', function () {
        $this->getJson('/api/v1/movies/12345')->assertStatus(422);
    });

    it('returns 422 for a UUID with wrong format', function () {
        $this->getJson('/api/v1/movies/xxxxxxxx-xxxx-xxxx-xxxx-xxxxxxxxxxxx')->assertStatus(422);
    });

    it('returns the correct error envelope on 422', function () {
        $response = $this->getJson('/api/v1/movies/bad-id')->assertStatus(422);

        expect($response->json('error'))->toHaveKeys(['code', 'category', 'message', 'details']);
        expect($response->json('error.category'))->toBe('validation');
        expect($response->json('error.code'))->toBe('VALIDATION_ERROR');
    });
});
