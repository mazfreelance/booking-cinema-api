<?php

namespace App\Http\Controllers;

use App\Exceptions\ValidationException;
use App\Http\Responses\ApiResponse;
use App\Services\BookingService;
use Illuminate\Http\JsonResponse;

/**
 * @OA\Tag(
 *     name="Bookings",
 *     description="Booking confirmation and retrieval"
 * )
 */
class BookingController extends Controller
{
    public function __construct(private readonly BookingService $bookingService) {}

    /**
     * Confirm a booking for an order whose payment has succeeded.
     *
     *
     * Runs inside a DB transaction with row-level locks on the order's
     * seat_status rows:
     * - Re-checks that every seat is still LOCKED; otherwise rolls back with no
     *   status change and no booking, returning a conflict "seats no longer
     * reserved".
     * - Flips every seat LOCKED → BOOKED durably and deletes the Redis locks.
     * - Creates a globally unique booking_reference and records that a
     * confirmation email is to be sent.
     * - Returns the movie title, seat identifiers, showtime, and total paid.
     * - Is idempotent per order: a second confirm returns the existing booking
     * reference and creates no additional booking.
     * - Returns a conflict when the payment was not successful.
     *
     * @OA\Post(
     *     path="/orders/{orderId}/confirm",
     *     operationId="confirmBooking",
     *     summary="Confirm a booking",
     *     description="Confirms the booking for a paid order: atomically flips every seat from LOCKED to BOOKED, creates a unique booking reference, records the confirmation email, and returns the confirmation. Idempotent per order.",
     *     tags={"Bookings"},
     *     security={{"bearerAuth": {}}},
     *     @OA\Parameter(
     *         name="orderId",
     *         in="path",
     *         required=true,
     *         description="UUID of the order to confirm",
     *         @OA\Schema(type="string", format="uuid")
     *     ),
     *     @OA\Response(
     *         response=200,
     *         description="Booking confirmed (or existing booking returned on idempotent replay)",
     *         @OA\JsonContent(
     *             @OA\Property(
     *                 property="data",
     *                 type="object",
     *                 @OA\Property(property="booking_reference", type="string", example="BK-AB12CD34EF"),
     *                 @OA\Property(property="order_id", type="string", format="uuid"),
     *                 @OA\Property(property="movie_title", type="string"),
     *                 @OA\Property(property="seat_ids", type="array", @OA\Items(type="string", format="uuid")),
     *                 @OA\Property(property="seats", type="array", @OA\Items(type="object")),
     *                 @OA\Property(property="showtime", type="object"),
     *                 @OA\Property(property="total_paid", type="string", example="7100.00"),
     *                 @OA\Property(property="email_recorded", type="boolean", example=true)
     *             )
     *         )
     *     ),
     *     @OA\Response(
     *         response=409,
     *         description="Payment was not successful, or one or more seats are no longer reserved",
     *         @OA\JsonContent(
     *             @OA\Property(
     *                 property="error",
     *                 type="object",
     *                 @OA\Property(property="code", type="string", example="CONFLICT"),
     *                 @OA\Property(property="category", type="string", example="conflict"),
     *                 @OA\Property(property="message", type="string"),
     *                 @OA\Property(property="details", type="object")
     *             )
     *         )
     *     ),
     *     @OA\Response(
     *         response=404,
     *         description="Order not found",
     *         @OA\JsonContent(
     *             @OA\Property(
     *                 property="error",
     *                 type="object",
     *                 @OA\Property(property="code", type="string", example="NOT_FOUND"),
     *                 @OA\Property(property="category", type="string", example="not_found"),
     *                 @OA\Property(property="message", type="string"),
     *                 @OA\Property(property="details", type="object")
     *             )
     *         )
     *     ),
     *     @OA\Response(
     *         response=422,
     *         description="Malformed order identifier",
     *         @OA\JsonContent(
     *             @OA\Property(
     *                 property="error",
     *                 type="object",
     *                 @OA\Property(property="code", type="string", example="VALIDATION_ERROR"),
     *                 @OA\Property(property="category", type="string", example="validation"),
     *                 @OA\Property(property="message", type="string"),
     *                 @OA\Property(property="details", type="object")
     *             )
     *         )
     *     )
     * )
     */
    public function confirm(string $orderId): JsonResponse
    {
        if (! $this->isValidUuid($orderId)) {
            throw new ValidationException(
                'The order identifier is invalid. A valid UUID is required.',
                ['order_id' => 'Must be a valid UUID.'],
            );
        }

        $confirmation = $this->bookingService->confirm($orderId);

        return ApiResponse::success($confirmation);
    }

    /**
     * Retrieve a booking confirmation by its booking reference.
     *
     *
     * Returns the movie title, seat identifiers, showtime, and total amount paid.
     *
     * @OA\Get(
     *     path="/bookings/{bookingReference}",
     *     operationId="getBooking",
     *     summary="Retrieve a booking confirmation",
     *     description="Returns the confirmation for a booking reference: movie title, seat identifiers, showtime, and total amount paid.",
     *     tags={"Bookings"},
     *     security={{"bearerAuth": {}}},
     *     @OA\Parameter(
     *         name="bookingReference",
     *         in="path",
     *         required=true,
     *         description="The booking reference issued at confirmation",
     *         @OA\Schema(type="string", example="BK-AB12CD34EF")
     *     ),
     *     @OA\Response(
     *         response=200,
     *         description="Booking confirmation returned successfully",
     *         @OA\JsonContent(
     *             @OA\Property(
     *                 property="data",
     *                 type="object",
     *                 @OA\Property(property="booking_reference", type="string", example="BK-AB12CD34EF"),
     *                 @OA\Property(property="order_id", type="string", format="uuid"),
     *                 @OA\Property(property="movie_title", type="string"),
     *                 @OA\Property(property="seat_ids", type="array", @OA\Items(type="string", format="uuid")),
     *                 @OA\Property(property="seats", type="array", @OA\Items(type="object")),
     *                 @OA\Property(property="showtime", type="object"),
     *                 @OA\Property(property="total_paid", type="string", example="7100.00"),
     *                 @OA\Property(property="email_recorded", type="boolean", example=true)
     *             )
     *         )
     *     ),
     *     @OA\Response(
     *         response=404,
     *         description="Booking not found",
     *         @OA\JsonContent(
     *             @OA\Property(
     *                 property="error",
     *                 type="object",
     *                 @OA\Property(property="code", type="string", example="NOT_FOUND"),
     *                 @OA\Property(property="category", type="string", example="not_found"),
     *                 @OA\Property(property="message", type="string"),
     *                 @OA\Property(property="details", type="object")
     *             )
     *         )
     *     )
     * )
     */
    public function show(string $bookingReference): JsonResponse
    {
        $confirmation = $this->bookingService->retrieve($bookingReference);

        return ApiResponse::success($confirmation);
    }

    // -------------------------------------------------------------------------
    // Private helpers
    // -------------------------------------------------------------------------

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
