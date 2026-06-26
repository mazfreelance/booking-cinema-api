<?php

namespace App\Http\Controllers;

use App\Exceptions\NotFoundException;
use App\Exceptions\ValidationException;
use App\Http\Resources\SeatingPlanResource;
use App\Http\Responses\ApiResponse;
use App\Models\SeatStatus;
use App\Models\Showtime;
use App\Services\SeatSnapshotService;
use Illuminate\Http\JsonResponse;

/**
 * @OA\Tag(
 *     name="Seating Plan",
 *     description="Seating plan retrieval for a showtime"
 * )
 */
class SeatingPlanController extends Controller
{
    public function __construct(private readonly SeatSnapshotService $snapshotService) {}

    /**
     * Return the full seating plan for a showtime.
     *
     *
     * - Returns every configured seat exactly once with row, column, price, and
     * live status.
     * - Status values are one of AVAILABLE | LOCKED | BOOKED | UNAVAILABLE.
     * - Price is a numeric value >= 0.00 and <= 999,999.99 NGN.
     * - Returns 404 when the showtimeId is a valid UUID but has no matching showtime.
     * - Returns 422 when the showtimeId is missing or malformed.
     *
     * Status merge rule (design.md – Catalog_Service, R5):
     *   For each seat, check Redis key `lock:{showtimeId}:{seatId}`.
     *   If the key exists → status is LOCKED (regardless of DB value).
     *   Otherwise → use the DB seat_status.status value.
     *
     * @OA\Get(
     *     path="/showtimes/{showtimeId}/seating-plan",
     *     operationId="getSeatingPlan",
     *     summary="Retrieve the seating plan for a showtime",
     *     description="Returns every seat configured for the showtime exactly once, with row, column, price, and the live merged seat status (DB status overlaid with Redis lock state).",
     *     tags={"Seating Plan"},
     *     @OA\Parameter(
     *         name="showtimeId",
     *         in="path",
     *         required=true,
     *         description="UUID of the showtime",
     *         @OA\Schema(type="string", format="uuid", example="550e8400-e29b-41d4-a716-446655440000")
     *     ),
     *     @OA\Response(
     *         response=200,
     *         description="Seating plan returned successfully",
     *         @OA\JsonContent(
     *             @OA\Property(
     *                 property="data",
     *                 type="array",
     *                 @OA\Items(
     *                     @OA\Property(property="seat_id",       type="string", format="uuid"),
     *                     @OA\Property(property="row_letter",    type="string", example="A"),
     *                     @OA\Property(property="column_number", type="integer", example=3),
     *                     @OA\Property(property="price",         type="string", example="3500.00"),
     *                     @OA\Property(
     *                         property="status",
     *                         type="string",
     *                         enum={"AVAILABLE","LOCKED","BOOKED","UNAVAILABLE"},
     *                         example="AVAILABLE"
     *                     )
     *                 )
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
     *         description="Missing or malformed showtime identifier",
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
    public function show(string $showtimeId): JsonResponse
    {
        // reject malformed / non-UUID identifiers with 422.
        if (! $this->isValidUuid($showtimeId)) {
            throw new ValidationException(
                'The showtime identifier is invalid. A valid UUID is required.',
                ['showtime_id' => 'Must be a valid UUID v4.'],
            );
        }

        // reject valid-but-missing showtime with 404.
        $showtime = Showtime::find($showtimeId);

        if ($showtime === null) {
            throw new NotFoundException('Showtime not found.');
        }

        // Fetch all SeatStatus rows for this showtime with the related Seat
        // eager-loaded so we have row_letter and column_number.
        $seatStatuses = SeatStatus::with('seat')
            ->where('showtime_id', $showtimeId)
            ->get();

        // Build the response, overlaying live Redis lock state for each seat.
        $seats = $seatStatuses->map(function (SeatStatus $seatStatus) use ($showtimeId): SeatingPlanResource {
            $overlayStatus = $this->snapshotService->resolveRedisOverlay($showtimeId, $seatStatus->seat_id);

            return new SeatingPlanResource($seatStatus, $overlayStatus);
        });

        return ApiResponse::success($seats->map->resolve()->values()->all());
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
