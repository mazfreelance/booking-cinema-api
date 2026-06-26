<?php

namespace App\Http\Controllers;

use App\Enums\SeatStatusEnum;
use App\Events\SeatStatusChanged;
use App\Exceptions\NotFoundException;
use App\Exceptions\SeatConflictException;
use App\Exceptions\ValidationException;
use App\Http\Concerns\ResolvesCustomerContext;
use App\Http\Responses\ApiResponse;
use App\Models\Showtime;
use App\Services\LockService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * @OA\Tag(
 *     name="Seat Locking",
 *     description="Acquire, extend, and release seat locks"
 * )
 */
class LockController extends Controller
{
    use ResolvesCustomerContext;

    public function __construct(private readonly LockService $lockService) {}

    /**
     * Acquire a seat lock for a showtime (first-come-first-serve).
     *
     * Uses an atomic SET NX PX operation in Redis so only one caller wins
     * when requests arrive concurrently.
     *
     * Success → 201 with lock_token and expires_in
     * Conflict → 409 with the specific conflict reason
     *
     *
     * @OA\Post(
     *     path="/showtimes/{showtimeId}/seats/{seatId}/lock",
     *     operationId="acquireSeatLock",
     *     summary="Acquire a seat lock",
     *     description="Atomically locks an AVAILABLE seat for the requesting customer. On success returns a Lock_Token valid for 120 seconds. On conflict returns the specific conflict reason.",
     *     tags={"Seat Locking"},
     *     security={{"bearerAuth": {}}},
     *     @OA\Parameter(
     *         name="showtimeId",
     *         in="path",
     *         required=true,
     *         description="UUID of the showtime",
     *         @OA\Schema(type="string", format="uuid", example="550e8400-e29b-41d4-a716-446655440000")
     *     ),
     *     @OA\Parameter(
     *         name="seatId",
     *         in="path",
     *         required=true,
     *         description="UUID of the seat",
     *         @OA\Schema(type="string", format="uuid", example="660e8400-e29b-41d4-a716-446655440001")
     *     ),
     *     @OA\Response(
     *         response=201,
     *         description="Seat lock acquired successfully",
     *         @OA\JsonContent(
     *             @OA\Property(
     *                 property="data",
     *                 type="object",
     *                 @OA\Property(property="lock_token",  type="string", format="uuid", description="Globally unique lock token"),
     *                 @OA\Property(property="seat_id",     type="string", format="uuid"),
     *                 @OA\Property(property="showtime_id", type="string", format="uuid"),
     *                 @OA\Property(property="status",      type="string", example="LOCKED"),
     *                 @OA\Property(property="expires_in",  type="integer", example=120, description="TTL in seconds")
     *             )
     *         )
     *     ),
     *     @OA\Response(
     *         response=409,
     *         description="Seat is already locked, booked, or unavailable",
     *         @OA\JsonContent(
     *             @OA\Property(
     *                 property="error",
     *                 type="object",
     *                 @OA\Property(property="code",     type="string", enum={"SEAT_ALREADY_LOCKED","SEAT_ALREADY_BOOKED","SEAT_UNAVAILABLE"}),
     *                 @OA\Property(property="category", type="string", example="conflict"),
     *                 @OA\Property(property="message",  type="string"),
     *                 @OA\Property(property="details",  type="object")
     *             )
     *         )
     *     ),
     *     @OA\Response(
     *         response=404,
     *         description="Showtime not found",
     *         @OA\JsonContent(
     *             @OA\Property(
     *                 property="error",
     *                 type="object",
     *                 @OA\Property(property="code",     type="string", example="NOT_FOUND"),
     *                 @OA\Property(property="category", type="string", example="not_found"),
     *                 @OA\Property(property="message",  type="string"),
     *                 @OA\Property(property="details",  type="object")
     *             )
     *         )
     *     ),
     *     @OA\Response(
     *         response=422,
     *         description="Missing or malformed identifier",
     *         @OA\JsonContent(
     *             @OA\Property(
     *                 property="error",
     *                 type="object",
     *                 @OA\Property(property="code",     type="string", example="VALIDATION_ERROR"),
     *                 @OA\Property(property="category", type="string", example="validation"),
     *                 @OA\Property(property="message",  type="string"),
     *                 @OA\Property(property="details",  type="object")
     *             )
     *         )
     *     )
     * )
     */
    public function acquire(Request $request, string $showtimeId, string $seatId): JsonResponse
    {
        // Validate path parameters (422 for malformed UUIDs).
        if (! $this->isValidUuid($showtimeId)) {
            throw new ValidationException(
                'The showtime identifier is invalid. A valid UUID is required.',
                ['showtime_id' => 'Must be a valid UUID.'],
            );
        }

        if (! $this->isValidUuid($seatId)) {
            throw new ValidationException(
                'The seat identifier is invalid. A valid UUID is required.',
                ['seat_id' => 'Must be a valid UUID.'],
            );
        }

        // Verify the showtime exists (404 for missing).
        if (Showtime::find($showtimeId) === null) {
            throw new NotFoundException('Showtime not found.');
        }

        // Customer identity comes from the Authorization bearer token.
        $customerId = $this->resolveCustomerId($request);

        // Attempt the atomic lock acquisition.
        $result = $this->lockService->acquire($showtimeId, $seatId, $customerId);

        if (is_string($result)) {
            // Lock was not acquired — throw the appropriate conflict exception.
            $this->throwConflict($result, $seatId);
        }

        // Lock acquired — publish the LOCKED event for real-time broadcast.
        SeatStatusChanged::dispatch($showtimeId, $seatId, SeatStatusEnum::Locked);

        return ApiResponse::success([
            'lock_token'  => $result['lock_token'],
            'seat_id'     => $seatId,
            'showtime_id' => $showtimeId,
            'status'      => SeatStatusEnum::Locked->value,
            'expires_in'  => $result['expires_in'],
        ], 201);
    }

    /**
     * Extend an active lock's TTL to 120 seconds from now.
     *
     * Validates the token and ownership. Expired or unknown token → 404.
     *
     *
     * @OA\Post(
     *     path="/locks/{lockToken}/extend",
     *     operationId="extendSeatLock",
     *     summary="Extend a seat lock TTL",
     *     description="Resets the TTL of an active seat lock to 120 seconds from the time of the request. Expired or unknown token returns 404.",
     *     tags={"Seat Locking"},
     *     security={{"bearerAuth": {}}},
     *     @OA\Parameter(
     *         name="lockToken",
     *         in="path",
     *         required=true,
     *         description="The lock token issued at acquisition",
     *         @OA\Schema(type="string", format="uuid")
     *     ),
     *     @OA\Response(
     *         response=200,
     *         description="Lock TTL reset successfully",
     *         @OA\JsonContent(
     *             @OA\Property(
     *                 property="data",
     *                 type="object",
     *                 @OA\Property(property="lock_token", type="string", format="uuid"),
     *                 @OA\Property(property="expires_in", type="integer", example=120)
     *             )
     *         )
     *     ),
     *     @OA\Response(
     *         response=404,
     *         description="Lock token not found or expired",
     *         @OA\JsonContent(
     *             @OA\Property(
     *                 property="error",
     *                 type="object",
     *                 @OA\Property(property="code",     type="string", example="NOT_FOUND"),
     *                 @OA\Property(property="category", type="string", example="not_found"),
     *                 @OA\Property(property="message",  type="string"),
     *                 @OA\Property(property="details",  type="object")
     *             )
     *         )
     *     ),
     *     @OA\Response(
     *         response=403,
     *         description="Lock belongs to a different customer",
     *         @OA\JsonContent(
     *             @OA\Property(
     *                 property="error",
     *                 type="object",
     *                 @OA\Property(property="code",     type="string", example="AUTHORIZATION_ERROR"),
     *                 @OA\Property(property="category", type="string", example="authorization"),
     *                 @OA\Property(property="message",  type="string"),
     *                 @OA\Property(property="details",  type="object")
     *             )
     *         )
     *     )
     * )
     */
    public function extend(Request $request, string $lockToken): JsonResponse
    {
        $customerId = $this->resolveCustomerId($request);

        // Throws NotFoundException (404) or AuthorizationException (403) on failure.
        $this->lockService->extend($lockToken, $customerId);

        return ApiResponse::success([
            'lock_token' => $lockToken,
            'expires_in' => 120,
        ]);
    }

    /**
     * Release an active lock, setting the seat back to AVAILABLE.
     *
     * Wrong owner → 403. Unknown / expired token → 404.
     *
     *
     * @OA\Delete(
     *     path="/locks/{lockToken}",
     *     operationId="releaseSeatLock",
     *     summary="Release a seat lock",
     *     description="Releases the caller's active seat lock, setting the seat back to AVAILABLE and publishing a real-time update. Wrong owner returns 403; unknown or expired token returns 404.",
     *     tags={"Seat Locking"},
     *     security={{"bearerAuth": {}}},
     *     @OA\Parameter(
     *         name="lockToken",
     *         in="path",
     *         required=true,
     *         description="The lock token issued at acquisition",
     *         @OA\Schema(type="string", format="uuid")
     *     ),
     *     @OA\Response(
     *         response=200,
     *         description="Lock released, seat is now AVAILABLE",
     *         @OA\JsonContent(
     *             @OA\Property(
     *                 property="data",
     *                 type="object",
     *                 @OA\Property(property="seat_id", type="string", format="uuid"),
     *                 @OA\Property(property="status",  type="string", example="AVAILABLE")
     *             )
     *         )
     *     ),
     *     @OA\Response(
     *         response=403,
     *         description="Lock belongs to a different customer",
     *         @OA\JsonContent(
     *             @OA\Property(
     *                 property="error",
     *                 type="object",
     *                 @OA\Property(property="code",     type="string", example="AUTHORIZATION_ERROR"),
     *                 @OA\Property(property="category", type="string", example="authorization"),
     *                 @OA\Property(property="message",  type="string"),
     *                 @OA\Property(property="details",  type="object")
     *             )
     *         )
     *     ),
     *     @OA\Response(
     *         response=404,
     *         description="Lock token not found or expired",
     *         @OA\JsonContent(
     *             @OA\Property(
     *                 property="error",
     *                 type="object",
     *                 @OA\Property(property="code",     type="string", example="NOT_FOUND"),
     *                 @OA\Property(property="category", type="string", example="not_found"),
     *                 @OA\Property(property="message",  type="string"),
     *                 @OA\Property(property="details",  type="object")
     *             )
     *         )
     *     )
     * )
     */
    public function release(Request $request, string $lockToken): JsonResponse
    {
        $customerId = $this->resolveCustomerId($request);

        // Throws NotFoundException (404) or AuthorizationException (403) on failure.
        $result = $this->lockService->release($lockToken, $customerId);

        // Publish AVAILABLE event for real-time broadcast.
        SeatStatusChanged::dispatch(
            $result['showtime_id'],
            $result['seat_id'],
            SeatStatusEnum::Available,
        );

        return ApiResponse::success([
            'seat_id' => $result['seat_id'],
            'status'  => $result['status'],
        ]);
    }

    // -------------------------------------------------------------------------
    // Private helpers
    // -------------------------------------------------------------------------

    /**
     * Throw the appropriate SeatConflictException for the given error code.
     *
     * @throws SeatConflictException
     */
    private function throwConflict(string $errorCode, string $seatId): never
    {
        [$message, $details] = match ($errorCode) {
            'SEAT_ALREADY_LOCKED' => [
                'The seat is already locked by another customer.',
                ['seat_id' => $seatId, 'conflict' => 'LOCKED'],
            ],
            'SEAT_ALREADY_BOOKED' => [
                'The seat is already booked and cannot be locked.',
                ['seat_id' => $seatId, 'conflict' => 'BOOKED'],
            ],
            'SEAT_UNAVAILABLE' => [
                'The seat is unavailable and cannot be locked.',
                ['seat_id' => $seatId, 'conflict' => 'UNAVAILABLE'],
            ],
            default => [
                'The seat cannot be locked.',
                ['seat_id' => $seatId],
            ],
        };

        throw new SeatConflictException($errorCode, $message, $details);
    }

    /**
     * Check whether the given value is a valid UUID (v1–v5, case-insensitive).
     */
    private function isValidUuid(mixed $value): bool
    {
        if (! is_string($value) || $value === '') {
            return false;
        }

        return (bool) preg_match(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-[1-5][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i',
            $value,
        );
    }
}
