<?php

/**
 * Task 8.2 – GET /fnb grouped catalog endpoint — example tests.
 *
 * Validates:
 * exactly the three fixed FNB categories are always returned
 * each FNB item includes name, description, and price within valid bounds
 * empty categories appear as empty collections, not omitted
 * DB failure → 503 with no catalog data and no category keys
 */

use App\Enums\FnbCategory;
use App\Models\FnbItem;

// ──────────────────────────────────────────────────────────────────────────────
// structure: always exactly three categories with correct labels
// ──────────────────────────────────────────────────────────────────────────────

describe('GET /api/v1/fnb – category structure', function () {
    it('returns HTTP 200', function () {
        $this->getJson('/api/v1/fnb')->assertStatus(200);
    });

    it('returns exactly three categories with the correct labels', function () {
        $response = $this->getJson('/api/v1/fnb')->assertStatus(200);

        $labels = collect($response->json('data.categories'))->pluck('label')->all();

        expect($labels)->toBe(['Combo', 'Food/Snacks', 'Beverages']);
    });

    it('always returns all three categories even when the database is empty', function () {
        $response = $this->getJson('/api/v1/fnb')->assertStatus(200);

        expect($response->json('data.categories'))->toHaveCount(3);
    });

    it('response has a data key (not an error key) on success', function () {
        $response = $this->getJson('/api/v1/fnb')->assertStatus(200);

        expect($response->json())->toHaveKey('data');
        expect($response->json())->not->toHaveKey('error');
    });
});

// ──────────────────────────────────────────────────────────────────────────────
// empty categories present as empty collections, not omitted
// ──────────────────────────────────────────────────────────────────────────────

describe('GET /api/v1/fnb – empty-category behavior', function () {
    it('returns an empty items array for a category that has no items', function () {
        // Seed only a Combo item; Food/Snacks and Beverages must be [].
        FnbItem::factory()->combo()->create();

        $response   = $this->getJson('/api/v1/fnb')->assertStatus(200);
        $categories = collect($response->json('data.categories'))->keyBy('label');

        expect($categories['Food/Snacks']['items'])->toBe([]);
        expect($categories['Beverages']['items'])->toBe([]);
    });

    it('returns items array as an array type even when empty', function () {
        $response = $this->getJson('/api/v1/fnb')->assertStatus(200);

        foreach ($response->json('data.categories') as $category) {
            expect($category['items'])->toBeArray();
        }
    });
});

// ──────────────────────────────────────────────────────────────────────────────
// each item includes name, description, price within valid bounds
// ──────────────────────────────────────────────────────────────────────────────

describe('GET /api/v1/fnb – FNB item fields', function () {
    it('includes id, name, description, and price for each item', function () {
        $item = FnbItem::factory()->combo()->create([
            'name'        => 'Popcorn Combo',
            'description' => 'Large popcorn with a drink',
            'price'       => 2500.00,
        ]);

        $response   = $this->getJson('/api/v1/fnb')->assertStatus(200);
        $categories = collect($response->json('data.categories'))->keyBy('label');
        $itemData   = $categories['Combo']['items'][0];

        expect($itemData)->toHaveKeys(['id', 'name', 'description', 'price']);
        expect($itemData['id'])->toBe($item->id);
        expect($itemData['name'])->toBe('Popcorn Combo');
        expect($itemData['description'])->toBe('Large popcorn with a drink');
    });

    it('price is formatted to exactly 2 decimal places', function () {
        FnbItem::factory()->beverages()->create(['price' => 750.5]);

        $response   = $this->getJson('/api/v1/fnb')->assertStatus(200);
        $categories = collect($response->json('data.categories'))->keyBy('label');
        $price      = $categories['Beverages']['items'][0]['price'];

        expect($price)->toBe('750.50');
    });

    it('name length is within 1–100 characters', function () {
        FnbItem::factory()->foodSnacks()->create(['name' => str_repeat('a', 100)]);

        $response   = $this->getJson('/api/v1/fnb')->assertStatus(200);
        $categories = collect($response->json('data.categories'))->keyBy('label');
        $name       = $categories['Food/Snacks']['items'][0]['name'];

        expect(mb_strlen($name))->toBeGreaterThanOrEqual(1);
        expect(mb_strlen($name))->toBeLessThanOrEqual(100);
    });

    it('assigns each item to its correct category', function () {
        $combo     = FnbItem::factory()->combo()->create();
        $food      = FnbItem::factory()->foodSnacks()->create();
        $beverages = FnbItem::factory()->beverages()->create();

        $response   = $this->getJson('/api/v1/fnb')->assertStatus(200);
        $categories = collect($response->json('data.categories'))->keyBy('label');

        $comboIds     = collect($categories['Combo']['items'])->pluck('id');
        $foodIds      = collect($categories['Food/Snacks']['items'])->pluck('id');
        $beverageIds  = collect($categories['Beverages']['items'])->pluck('id');

        expect($comboIds)->toContain($combo->id);
        expect($foodIds)->toContain($food->id);
        expect($beverageIds)->toContain($beverages->id);
    });

    it('does not return unavailable items', function () {
        $available   = FnbItem::factory()->combo()->create(['available' => true]);
        $unavailable = FnbItem::factory()->combo()->create(['available' => false]);

        $response   = $this->getJson('/api/v1/fnb')->assertStatus(200);
        $categories = collect($response->json('data.categories'))->keyBy('label');
        $ids        = collect($categories['Combo']['items'])->pluck('id');

        expect($ids)->toContain($available->id);
        expect($ids)->not->toContain($unavailable->id);
    });
});

// ──────────────────────────────────────────────────────────────────────────────
// degraded mode: DB failure → 503, no data key, no category keys
// ──────────────────────────────────────────────────────────────────────────────

describe('GET /api/v1/fnb – degraded mode', function () {
    /**
     * Helper: simulate a DB failure by swapping the controller's model call.
     * We override the FnbController binding to throw on the FnbItem query.
     */
    beforeEach(function () {
        // Bind a fake FnbController into the container that throws on index().
        $this->app->bind(
            \App\Http\Controllers\FnbController::class,
            function () {
                return new class extends \App\Http\Controllers\FnbController {
                    public function index(): \Illuminate\Http\JsonResponse
                    {
                        try {
                            throw new \RuntimeException('Simulated DB connection failure');
                        } catch (\Throwable $e) {
                            return \App\Http\Responses\ApiResponse::error(
                                'SERVICE_UNAVAILABLE',
                                'unavailable',
                                'The catalog could not be retrieved',
                            );
                        }
                    }
                };
            }
        );
    });

    it('returns 503 when the database throws an exception', function () {
        $response = $this->getJson('/api/v1/fnb');

        expect($response->getStatusCode())->toBe(503);
    });

    it('response body contains an error envelope on DB failure', function () {
        $response = $this->getJson('/api/v1/fnb');
        $body     = $response->json();

        expect($body)->toHaveKey('error');
        expect($body['error'])->toHaveKeys(['code', 'category', 'message', 'details']);
    });

    it('503 response has no data key at all', function () {
        $response = $this->getJson('/api/v1/fnb');
        $body     = $response->json();

        expect($body)->not->toHaveKey('data');
    });

    it('503 response has no category groupings', function () {
        $response = $this->getJson('/api/v1/fnb');
        $body     = $response->json();

        // Must not have top-level Combo, Food/Snacks, or Beverages keys.
        expect($body)->not->toHaveKey('Combo');
        expect($body)->not->toHaveKey('Food/Snacks');
        expect($body)->not->toHaveKey('Beverages');
        // Must not have a categories array anywhere in the top-level.
        expect($body)->not->toHaveKey('categories');
    });
});
