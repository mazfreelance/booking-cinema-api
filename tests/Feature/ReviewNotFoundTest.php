<?php

/**
 * Task 4.2 – GET /movies/{movieId}/reviews not-found tests.
 *
 * Validates:
 * 404 with correct error envelope when movieId is valid UUID but does not exist;
 *          no data returned alongside the error.
 */

use Illuminate\Support\Str;

// ──────────────────────────────────────────────────────────────────────────────
// 404 for a well-formed UUID that does not exist
// ──────────────────────────────────────────────────────────────────────────────

describe('GET /api/v1/movies/{movieId}/reviews – not found', function () {
    it('returns 404 when movieId is a valid UUID but does not exist', function () {
        $nonExistentId = Str::uuid()->toString();

        $this->getJson("/api/v1/movies/{$nonExistentId}/reviews")
            ->assertStatus(404);
    });

    it('returns an error envelope with code, category, and message on 404', function () {
        $nonExistentId = Str::uuid()->toString();

        $response = $this->getJson("/api/v1/movies/{$nonExistentId}/reviews")
            ->assertStatus(404);

        expect($response->json('error'))->toHaveKeys(['code', 'category', 'message']);
        expect($response->json('error.category'))->toBe('not_found');
        expect($response->json('error.code'))->toBe('NOT_FOUND');
        expect($response->json('error.message'))->toBeString()->not->toBeEmpty();
    });

    it('does not return a data key alongside the 404 error', function () {
        $nonExistentId = Str::uuid()->toString();

        $response = $this->getJson("/api/v1/movies/{$nonExistentId}/reviews")
            ->assertStatus(404);

        expect($response->json('data'))->toBeNull();
    });
});
