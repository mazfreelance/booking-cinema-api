<?php

namespace App\Http\Responses;

use Illuminate\Http\JsonResponse;

/**
 * Centralised response factory for the Cinema Booking API.
 *
 * Success envelope:
 *   { "data": { ... }, "meta": { ... } }   (meta is optional)
 *
 * Error envelope:
 *   { "error": { "code": "...", "category": "...", "message": "...", "details": {} } }
 *
 * Category → HTTP status mapping
 *   validation      → 422
 *   not_found       → 404
 *   conflict        → 409
 *   authorization   → 403
 *   unavailable     → 503
 *   payment_failed  → 200  (special: payment failure is returned with 200 + FAILED body)
 */
final class ApiResponse
{
    private const CATEGORY_STATUS_MAP = [
        'validation'     => 422,
        'not_found'      => 404,
        'conflict'       => 409,
        'authorization'  => 403,
        'unavailable'    => 503,
        'payment_failed' => 200,
    ];

    /**
     * Return a successful response.
     *
     * @param  mixed  $data   The primary payload.
     * @param  int    $status HTTP status code (default 200).
     * @param  array  $meta   Optional pagination / metadata to include alongside data.
     */
    public static function success(mixed $data, int $status = 200, array $meta = []): JsonResponse
    {
        $body = ['data' => $data];

        if ($meta !== []) {
            $body['meta'] = $meta;
        }

        return response()->json($body, $status);
    }

    /**
     * Return an error response using the standard error envelope.
     *
     * @param  string      $code       Machine-readable error code, e.g. "MOVIE_NOT_FOUND".
     * @param  string      $category   One of: validation, not_found, conflict, authorization,
     *                                 unavailable, payment_failed.
     * @param  string      $message    Human-readable description.
     * @param  array       $details    Optional structured details (field errors, conflicting ids, …).
     * @param  int|null    $httpStatus Override the auto-derived HTTP status.
     */
    public static function error(
        string $code,
        string $category,
        string $message,
        array $details = [],
        ?int $httpStatus = null,
    ): JsonResponse {
        $status = $httpStatus ?? self::CATEGORY_STATUS_MAP[$category] ?? 500;

        return response()->json([
            'error' => [
                'code'     => $code,
                'category' => $category,
                'message'  => $message,
                'details'  => $details,
            ],
        ], $status);
    }

    /**
     * Convenience factory for the payment_failed category.
     *
     * Payment failure is surfaced as HTTP 200 with a FAILED status body so
     * the client can distinguish a network/server error (non-2xx) from a
     * declined transaction (200 FAILED).
     *
     * @param  string  $failureReason  The reason the simulated payment was declined.
     */
    public static function paymentFailed(string $failureReason): JsonResponse
    {
        return self::error(
            code: 'PAYMENT_FAILED',
            category: 'payment_failed',
            message: 'Payment was not successful.',
            details: ['failure_reason' => $failureReason],
        );
    }

    /**
     * Resolve the HTTP status code for a given error category.
     * Useful for tests and handler logic without constructing a full response.
     */
    public static function statusForCategory(string $category): int
    {
        return self::CATEGORY_STATUS_MAP[$category] ?? 500;
    }
}
