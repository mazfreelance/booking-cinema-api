<?php

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| Feature tests use the Laravel TestCase so the full application container
| is available. Unit tests stay on the lighter PHPUnit base.
|
*/

uses(
    Tests\TestCase::class,
    Illuminate\Foundation\Testing\RefreshDatabase::class,
)->in('Feature');

/*
|--------------------------------------------------------------------------
| Property-Based Testing helpers
|--------------------------------------------------------------------------
|
| Eris is used for property-based tests. The ERIS_REPEAT environment
| variable (set to 100 in phpunit.xml) controls the minimum number of
| generated cases per property.
|
| Convention: property tests are tagged with a dataset comment referencing
| the design.md property number, e.g.:
|   // Feature: cinema-booking-api, Property 12: ...
|   // Validates: Requirements 6.1
|
*/

/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
*/

expect()->extend('toBeValidUuid', function () {
    return $this->toMatch(
        '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/'
    );
});

expect()->extend('toBeValidNgnAmount', function () {
    return $this->toBeFloat()
        ->and($this->value)->toBeGreaterThanOrEqual(0.0);
});

/*
|--------------------------------------------------------------------------
| Global helpers
|--------------------------------------------------------------------------
*/

/**
 * Returns the configured Eris repeat count (minimum generated cases).
 * Reads from the ERIS_REPEAT env var set in phpunit.xml (default 100).
 */
function erisRepeat(): int
{
    return (int) (env('ERIS_REPEAT', 100));
}
