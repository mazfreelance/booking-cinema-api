<?php

namespace App\Http\Controllers;

use App\Events\SeatSnapshot;
use App\Exceptions\NotFoundException;
use App\Exceptions\ValidationException;
use App\Http\Responses\ApiResponse;
use App\Models\Showtime;
use App\Services\SeatSnapshotService;
use Illuminate\Http\JsonResponse;

/**
 * @OA\Tag(
 *     name="Realtime",
 *     description="Real-time seat-status subscription (WebSocket via Laravel Reverb)"
 * )
 */
class RealtimeController extends Controller
{
    public function __construct(private readonly SeatSnapshotService $snapshotService) {}

    /**
     * Establish a subscription to a showtime's seat-status channel and return
     * the initial snapshot.
     *
     * Clients connect over WebSocket and subscribe to the `showtime.{showtimeId}`
     * channel (authorized in routes/channels.php). This endpoint establishes the
     * subscription server-side: it validates the showtime, builds the current
     * status of every seat (durable DB status overlaid with live Redis LOCKED
     * state), and emits a `snapshot` broadcast event on the channel so the
     * snapshot reaches the subscriber within 1 second. The snapshot
     * is also returned in the HTTP response body for immediate use.
     *
     * A request for a showtime that does not exist is rejected with 404 and no
     * snapshot is emitted, so no partial subscription is registered.
     *
     *
     * @OA\Post(
     *     path="/showtimes/{showtimeId}/subscribe",
     *     operationId="subscribeToShowtime",
     *     summary="Subscribe to a showtime's real-time seat-status channel",
     *     description="Establishes a subscription to the showtime.{showtimeId} channel and returns the initial seat-status snapshot. A `snapshot` event is also broadcast on the channel within 1 second. Unknown showtimes are rejected with 404 and no subscription is registered.",
     *     tags={"Realtime"},
     *     @OA\Parameter(
     *         name="showtimeId",
     *         in="path",
     *         required=true,
     *         description="UUID of the showtime",
     *         @OA\Schema(type="string", format="uuid", example="550e8400-e29b-41d4-a716-446655440000")
     *     ),
     *     @OA\Response(
     *         response=200,
     *         description="Subscription established; initial snapshot returned",
     *         @OA\JsonContent(
     *             @OA\Property(
     *                 property="data",
     *                 type="object",
     *                 @OA\Property(property="channel", type="string", example="showtime.550e8400-e29b-41d4-a716-446655440000"),
     *                 @OA\Property(property="event",   type="string", example="snapshot"),
     *                 @OA\Property(
     *                     property="seats",
     *                     type="array",
     *                     @OA\Items(
     *                         @OA\Property(property="seat_id", type="string", format="uuid"),
     *                         @OA\Property(
     *                             property="status",
     *                             type="string",
     *                             enum={"AVAILABLE","LOCKED","BOOKED","UNAVAILABLE"},
     *                             example="AVAILABLE"
     *                         )
     *                     )
     *                 )
     *             )
     *         )
     *     ),
     *     @OA\Response(
     *         response=404,
     *         description="Showtime not found — subscription rejected, no partial subscription registered",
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
    public function subscribe(string $showtimeId): JsonResponse
    {
        // / reject malformed identifiers with 422 before any work.
        if (! $this->isValidUuid($showtimeId)) {
            throw new ValidationException(
                'The showtime identifier is invalid. A valid UUID is required.',
                ['showtime_id' => 'Must be a valid UUID.'],
            );
        }

        // reject a subscription to an unknown showtime; emit no snapshot
        // and register no partial subscription.
        if (Showtime::find($showtimeId) === null) {
            throw new NotFoundException('Showtime not found.');
        }

        // Build the authoritative current status of every seat.
        $seats = $this->snapshotService->statusesFor($showtimeId);

        // Emit the snapshot on the showtime channel so it reaches the subscriber
        // within 1 second (ShouldBroadcastNow guarantees synchronous dispatch).
        SeatSnapshot::dispatch($showtimeId, $seats);

        return ApiResponse::success([
            'channel' => "showtime.{$showtimeId}",
            'event'   => 'snapshot',
            'seats'   => $seats,
        ]);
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
