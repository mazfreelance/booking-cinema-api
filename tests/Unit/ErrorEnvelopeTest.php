<?php

use App\Exceptions\AuthorizationException;
use App\Exceptions\ConflictException;
use App\Exceptions\NotFoundException;
use App\Exceptions\ServiceUnavailableException;
use App\Exceptions\ValidationException;
use App\Http\Responses\ApiResponse;

// Wire the Laravel application container so response() and DB facades work.
uses(Tests\TestCase::class);

// ──────────────────────────────────────────────────────────────────────────────
// 1. Category → HTTP status mapping (Requirements 1.5, 8.3, 11.6)
// ──────────────────────────────────────────────────────────────────────────────

describe('ApiResponse::statusForCategory', function () {
    it('maps validation to 422', function () {
        expect(ApiResponse::statusForCategory('validation'))->toBe(422);
    });

    it('maps not_found to 404', function () {
        expect(ApiResponse::statusForCategory('not_found'))->toBe(404);
    });

    it('maps conflict to 409', function () {
        expect(ApiResponse::statusForCategory('conflict'))->toBe(409);
    });

    it('maps authorization to 403', function () {
        expect(ApiResponse::statusForCategory('authorization'))->toBe(403);
    });

    it('maps unavailable to 503', function () {
        expect(ApiResponse::statusForCategory('unavailable'))->toBe(503);
    });

    it('maps payment_failed to 200', function () {
        expect(ApiResponse::statusForCategory('payment_failed'))->toBe(200);
    });

    it('returns 500 for an unknown category', function () {
        expect(ApiResponse::statusForCategory('unknown_category'))->toBe(500);
    });
});

// ──────────────────────────────────────────────────────────────────────────────
// 2. Error envelope JSON shape (Requirements 1.5, 8.3, 11.6)
// ──────────────────────────────────────────────────────────────────────────────

describe('ApiResponse::error envelope shape', function () {
    it('produces the expected top-level error key', function () {
        $response = ApiResponse::error('MOVIE_NOT_FOUND', 'not_found', 'Movie not found');
        $body = $response->getData(true);

        expect($body)->toHaveKey('error');
        expect($body)->not->toHaveKey('data');
    });

    it('contains all required envelope fields', function () {
        $response = ApiResponse::error('MOVIE_NOT_FOUND', 'not_found', 'Movie not found');
        $error = $response->getData(true)['error'];

        expect($error)->toHaveKeys(['code', 'category', 'message', 'details']);
    });

    it('serialises the supplied values correctly', function () {
        $details = ['field' => 'movie_id', 'reason' => 'not found'];
        $response = ApiResponse::error('MOVIE_NOT_FOUND', 'not_found', 'Movie not found', $details);
        $error = $response->getData(true)['error'];

        expect($error['code'])->toBe('MOVIE_NOT_FOUND');
        expect($error['category'])->toBe('not_found');
        expect($error['message'])->toBe('Movie not found');
        expect($error['details'])->toBe($details);
    });

    it('defaults details to an empty array when omitted', function () {
        $response = ApiResponse::error('CONFLICT', 'conflict', 'Seat already locked');
        $error = $response->getData(true)['error'];

        expect($error['details'])->toBe([]);
    });

    it('sets the HTTP status code from the category', function () {
        $response = ApiResponse::error('VALIDATION_ERROR', 'validation', 'Invalid input');

        expect($response->getStatusCode())->toBe(422);
    });

    it('allows overriding the HTTP status code', function () {
        $response = ApiResponse::error('CUSTOM', 'validation', 'Bad', [], 400);

        expect($response->getStatusCode())->toBe(400);
    });
});

// ──────────────────────────────────────────────────────────────────────────────
// 3. Success envelope shape
// ──────────────────────────────────────────────────────────────────────────────

describe('ApiResponse::success envelope shape', function () {
    it('wraps payload under the data key', function () {
        $response = ApiResponse::success(['id' => 'abc123']);
        $body = $response->getData(true);

        expect($body)->toHaveKey('data');
        expect($body['data'])->toBe(['id' => 'abc123']);
    });

    it('does not include meta when not provided', function () {
        $response = ApiResponse::success(['id' => 'abc123']);
        $body = $response->getData(true);

        expect($body)->not->toHaveKey('meta');
    });

    it('defaults to HTTP 200', function () {
        $response = ApiResponse::success([]);

        expect($response->getStatusCode())->toBe(200);
    });

    it('accepts a custom HTTP status code', function () {
        $response = ApiResponse::success([], 201);

        expect($response->getStatusCode())->toBe(201);
    });
});

// ──────────────────────────────────────────────────────────────────────────────
// 4. Success envelope includes meta when provided
// ──────────────────────────────────────────────────────────────────────────────

describe('ApiResponse::success meta field', function () {
    it('includes meta alongside data when supplied', function () {
        $meta = ['total' => 42, 'page' => 1];
        $response = ApiResponse::success(['items' => []], 200, $meta);
        $body = $response->getData(true);

        expect($body)->toHaveKeys(['data', 'meta']);
        expect($body['meta'])->toBe($meta);
    });

    it('does not include meta when an empty array is passed', function () {
        $response = ApiResponse::success(['items' => []], 200, []);
        $body = $response->getData(true);

        expect($body)->not->toHaveKey('meta');
    });
});

// ──────────────────────────────────────────────────────────────────────────────
// 5. paymentFailed returns HTTP 200 with payment_failed category
// ──────────────────────────────────────────────────────────────────────────────

describe('ApiResponse::paymentFailed', function () {
    it('returns HTTP 200', function () {
        $response = ApiResponse::paymentFailed('Insufficient funds');

        expect($response->getStatusCode())->toBe(200);
    });

    it('uses the payment_failed category', function () {
        $response = ApiResponse::paymentFailed('Insufficient funds');
        $error = $response->getData(true)['error'];

        expect($error['category'])->toBe('payment_failed');
    });

    it('uses the PAYMENT_FAILED code', function () {
        $response = ApiResponse::paymentFailed('Declined');
        $error = $response->getData(true)['error'];

        expect($error['code'])->toBe('PAYMENT_FAILED');
    });

    it('includes the failure reason in details', function () {
        $response = ApiResponse::paymentFailed('Card expired');
        $error = $response->getData(true)['error'];

        expect($error['details']['failure_reason'])->toBe('Card expired');
    });
});

// ──────────────────────────────────────────────────────────────────────────────
// 6. Exception classes: getCategory() and getErrorCode() (Requirements 1.5, 8.3)
// ──────────────────────────────────────────────────────────────────────────────

describe('ValidationException', function () {
    it('has category validation', function () {
        expect((new ValidationException('bad input'))->getCategory())->toBe('validation');
    });

    it('has code VALIDATION_ERROR', function () {
        expect((new ValidationException('bad input'))->getErrorCode())->toBe('VALIDATION_ERROR');
    });
});

describe('NotFoundException', function () {
    it('has category not_found', function () {
        expect((new NotFoundException('missing'))->getCategory())->toBe('not_found');
    });

    it('has code NOT_FOUND', function () {
        expect((new NotFoundException('missing'))->getErrorCode())->toBe('NOT_FOUND');
    });
});

describe('ConflictException', function () {
    it('has category conflict', function () {
        expect((new ConflictException('conflict'))->getCategory())->toBe('conflict');
    });

    it('has code CONFLICT', function () {
        expect((new ConflictException('conflict'))->getErrorCode())->toBe('CONFLICT');
    });
});

describe('AuthorizationException', function () {
    it('has category authorization', function () {
        expect((new AuthorizationException('forbidden'))->getCategory())->toBe('authorization');
    });

    it('has code AUTHORIZATION_ERROR', function () {
        expect((new AuthorizationException('forbidden'))->getErrorCode())->toBe('AUTHORIZATION_ERROR');
    });
});

describe('ServiceUnavailableException', function () {
    it('has category unavailable', function () {
        expect((new ServiceUnavailableException('down'))->getCategory())->toBe('unavailable');
    });

    it('has code SERVICE_UNAVAILABLE', function () {
        expect((new ServiceUnavailableException('down'))->getErrorCode())->toBe('SERVICE_UNAVAILABLE');
    });
});

// ──────────────────────────────────────────────────────────────────────────────
// 7. No-write guarantee: instantiating / throwing exceptions fires no DB queries
//    (Requirements 1.5, 8.3, 11.6)
// ──────────────────────────────────────────────────────────────────────────────

describe('No-write guarantee on error paths', function () {
    /**
     * Spy on the DB and assert zero queries are executed when the given
     * callable is run.  Uses Laravel's DB::listen() which fires for every
     * executed query regardless of connection.
     */
    function assertNoDbQueries(callable $action): void
    {
        $queries = [];

        \Illuminate\Support\Facades\DB::listen(static function ($query) use (&$queries): void {
            $queries[] = $query->sql;
        });

        $action();

        expect($queries)->toBeEmpty('Expected no DB queries but got: ' . implode(', ', $queries));
    }

    it('fires no DB queries when ValidationException is instantiated and thrown', function () {
        assertNoDbQueries(function () {
            try {
                throw new ValidationException('bad input', ['field' => 'movie_id']);
            } catch (ValidationException) {
                // swallow
            }
        });
    });

    it('fires no DB queries when NotFoundException is instantiated and thrown', function () {
        assertNoDbQueries(function () {
            try {
                throw new NotFoundException('resource missing');
            } catch (NotFoundException) {
                // swallow
            }
        });
    });

    it('fires no DB queries when AuthorizationException is instantiated and thrown', function () {
        assertNoDbQueries(function () {
            try {
                throw new AuthorizationException('access denied');
            } catch (AuthorizationException) {
                // swallow
            }
        });
    });
});
