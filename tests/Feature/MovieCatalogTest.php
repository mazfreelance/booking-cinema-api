<?php

/**
 * Task 3.1 – GET /movies grouped catalog endpoint.
 *
 * Validates:
 * exactly the three fixed categories are always returned
 * empty categories appear as empty collections, not omitted
 * each movie entry includes id, title, and poster_ref
 */

use App\Enums\MovieCategory;
use App\Models\Movie;

// ──────────────────────────────────────────────────────────────────────────────
// Helpers
// ──────────────────────────────────────────────────────────────────────────────

function makeMovie(MovieCategory $category): Movie
{
    return Movie::factory()->create(['category' => $category]);
}

// ──────────────────────────────────────────────────────────────────────────────
// always exactly three categories with the correct labels
// ──────────────────────────────────────────────────────────────────────────────

describe('GET /api/v1/movies – category structure', function () {
    it('returns HTTP 200', function () {
        $this->getJson('/api/v1/movies')->assertStatus(200);
    });

    it('returns exactly three categories with the correct labels', function () {
        $response = $this->getJson('/api/v1/movies')->assertStatus(200);

        $labels = collect($response->json('data.categories'))->pluck('label')->all();

        expect($labels)->toBe([
            'New Releases',
            'Popular in cinemas',
            'Recommended for you',
        ]);
    });

    it('always returns all three categories even when the database is empty', function () {
        // No movies seeded – all three must still be present.
        $response = $this->getJson('/api/v1/movies')->assertStatus(200);

        expect($response->json('data.categories'))->toHaveCount(3);
    });
});

// ──────────────────────────────────────────────────────────────────────────────
// empty categories are present as empty collections, not omitted
// ──────────────────────────────────────────────────────────────────────────────

describe('GET /api/v1/movies – empty-category behavior', function () {
    it('returns an empty movies array for a category that has no movies', function () {
        // Seed only New Releases; Popular in cinemas and Recommended must be [].
        makeMovie(MovieCategory::NewReleases);

        $response = $this->getJson('/api/v1/movies')->assertStatus(200);

        $categories = collect($response->json('data.categories'))->keyBy('label');

        expect($categories['Popular in cinemas']['movies'])->toBe([]);
        expect($categories['Recommended for you']['movies'])->toBe([]);
    });

    it('returns movies array as an array type even when empty', function () {
        $response = $this->getJson('/api/v1/movies')->assertStatus(200);

        foreach ($response->json('data.categories') as $category) {
            expect($category['movies'])->toBeArray();
        }
    });
});

// ──────────────────────────────────────────────────────────────────────────────
// each movie entry includes id, title, and poster_ref
// ──────────────────────────────────────────────────────────────────────────────

describe('GET /api/v1/movies – movie resource fields', function () {
    it('includes id, title, and poster_ref for each movie', function () {
        $movie = makeMovie(MovieCategory::NewReleases);

        $response = $this->getJson('/api/v1/movies')->assertStatus(200);

        $categories = collect($response->json('data.categories'))->keyBy('label');
        $movieData  = $categories['New Releases']['movies'][0];

        expect($movieData)->toHaveKeys(['id', 'title', 'poster_ref']);
        expect($movieData['id'])->toBe($movie->id);
        expect($movieData['title'])->toBe($movie->title);
        expect($movieData['poster_ref'])->toBe($movie->poster_ref);
    });

    it('assigns each movie to its correct category', function () {
        $newRelease  = makeMovie(MovieCategory::NewReleases);
        $popular     = makeMovie(MovieCategory::PopularInCinemas);
        $recommended = makeMovie(MovieCategory::RecommendedForYou);

        $response   = $this->getJson('/api/v1/movies')->assertStatus(200);
        $categories = collect($response->json('data.categories'))->keyBy('label');

        $newReleaseIds  = collect($categories['New Releases']['movies'])->pluck('id');
        $popularIds     = collect($categories['Popular in cinemas']['movies'])->pluck('id');
        $recommendedIds = collect($categories['Recommended for you']['movies'])->pluck('id');

        expect($newReleaseIds)->toContain($newRelease->id);
        expect($popularIds)->toContain($popular->id);
        expect($recommendedIds)->toContain($recommended->id);
    });

    it('does not expose fields beyond id, title, and poster_ref', function () {
        makeMovie(MovieCategory::PopularInCinemas);

        $response   = $this->getJson('/api/v1/movies')->assertStatus(200);
        $categories = collect($response->json('data.categories'))->keyBy('label');
        $movieData  = $categories['Popular in cinemas']['movies'][0];

        $allowedKeys = ['id', 'title', 'poster_ref'];
        foreach (array_keys($movieData) as $key) {
            expect($allowedKeys)->toContain($key);
        }
    });

    it('returns a valid UUID as the movie id', function () {
        makeMovie(MovieCategory::RecommendedForYou);

        $response   = $this->getJson('/api/v1/movies')->assertStatus(200);
        $categories = collect($response->json('data.categories'))->keyBy('label');
        $id         = $categories['Recommended for you']['movies'][0]['id'];

        expect($id)->toBeValidUuid();
    });
});
