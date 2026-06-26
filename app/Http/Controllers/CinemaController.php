<?php

namespace App\Http\Controllers;

use App\Exceptions\NotFoundException;
use App\Exceptions\ValidationException;
use App\Http\Resources\CinemaResource;
use App\Http\Resources\HallResource;
use App\Http\Resources\ShowtimeResource;
use App\Http\Responses\ApiResponse;
use App\Models\Cinema;
use App\Models\Hall;
use App\Models\Location;
use App\Models\Movie;
use App\Models\Showtime;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CinemaController extends Controller
{
    /**
     * Return all cinemas for a given location.
     *
     *
     * - Returns each cinema's id and name.
     * - Returns an empty array when the location exists but has no cinemas.
     * - Returns 404 when the locationId does not exist.
     *
     * @OA\Get(
     *     path="/locations/{locationId}/cinemas",
     *     operationId="listCinemasByLocation",
     *     summary="List cinemas for a location",
     *     description="Returns all cinemas associated with the given location. Returns an empty array if the location exists but has no cinemas.",
     *     tags={"Catalog"},
     *     @OA\Parameter(
     *         name="locationId",
     *         in="path",
     *         required=true,
     *         description="UUID of the location",
     *         @OA\Schema(type="string", format="uuid")
     *     ),
     *     @OA\Response(
     *         response=200,
     *         description="List of cinemas (may be empty)",
     *         @OA\JsonContent(
     *             @OA\Property(
     *                 property="data",
     *                 type="array",
     *                 @OA\Items(
     *                     @OA\Property(property="id", type="string", format="uuid"),
     *                     @OA\Property(property="name", type="string")
     *                 )
     *             )
     *         )
     *     ),
     *     @OA\Response(response=404, description="Location not found")
     * )
     */
    public function cinemasByLocation(string $locationId): JsonResponse
    {
        $location = Location::find($locationId);

        if ($location === null) {
            throw new NotFoundException('Location not found.');
        }

        $cinemas = Cinema::where('location_id', $locationId)->get();

        return ApiResponse::success(
            CinemaResource::collection($cinemas)->resolve()
        );
    }

    /**
     * Return all halls for a given cinema, including their seat price range.
     *
     *
     * - Returns each hall's name, screen_format, and price_range {min, max} in NGN.
     * - price_range is derived from the min/max of the hall's seats' base_price column.
     * - Returns 404 when the cinemaId does not exist.
     *
     * @OA\Get(
     *     path="/cinemas/{cinemaId}/halls",
     *     operationId="listHallsByCinema",
     *     summary="List halls for a cinema",
     *     description="Returns each hall with its name, screen format, and ticket price range (min/max of seat base prices in NGN).",
     *     tags={"Catalog"},
     *     @OA\Parameter(
     *         name="cinemaId",
     *         in="path",
     *         required=true,
     *         description="UUID of the cinema",
     *         @OA\Schema(type="string", format="uuid")
     *     ),
     *     @OA\Response(
     *         response=200,
     *         description="List of halls (may be empty)",
     *         @OA\JsonContent(
     *             @OA\Property(
     *                 property="data",
     *                 type="array",
     *                 @OA\Items(
     *                     @OA\Property(property="id", type="string", format="uuid"),
     *                     @OA\Property(property="name", type="string"),
     *                     @OA\Property(property="screen_format", type="string"),
     *                     @OA\Property(
     *                         property="price_range",
     *                         type="object",
     *                         @OA\Property(property="min", type="string", example="1500.00"),
     *                         @OA\Property(property="max", type="string", example="8000.00")
     *                     )
     *                 )
     *             )
     *         )
     *     ),
     *     @OA\Response(response=404, description="Cinema not found")
     * )
     */
    public function hallsByCinema(string $cinemaId): JsonResponse
    {
        $cinema = Cinema::find($cinemaId);

        if ($cinema === null) {
            throw new NotFoundException('Cinema not found.');
        }

        // Load halls with aggregated seat price range in one query.
        $halls = Hall::where('cinema_id', $cinemaId)
            ->leftJoin('seats', 'halls.id', '=', 'seats.hall_id')
            ->selectRaw('halls.*, MIN(seats.base_price) as price_min, MAX(seats.base_price) as price_max')
            ->groupBy('halls.id')
            ->get();

        return ApiResponse::success(
            HallResource::collection($halls)->resolve()
        );
    }

    /**
     * Return available showtimes filtered by movie, hall, and date.
     *
     *
     * - Returns showtime_id, start_time (ISO 8601), ticket_price in NGN.
     * - Returns empty array (200) when no screenings match.
     * - Returns 404 when movieId or hallId do not exist.
     * - Returns 422 + explicit empty data array when date is absent or not ISO 8601.
     *
     * @OA\Get(
     *     path="/showtimes",
     *     operationId="listShowtimes",
     *     summary="List showtimes for a movie, hall, and date",
     *     description="Returns available time slots for a specific movie/hall/date combination. Returns 422 with an explicit empty result set when the date is absent or not in ISO 8601 date format.",
     *     tags={"Catalog"},
     *     @OA\Parameter(
     *         name="movieId",
     *         in="query",
     *         required=true,
     *         description="UUID of the movie",
     *         @OA\Schema(type="string", format="uuid")
     *     ),
     *     @OA\Parameter(
     *         name="hallId",
     *         in="query",
     *         required=true,
     *         description="UUID of the hall",
     *         @OA\Schema(type="string", format="uuid")
     *     ),
     *     @OA\Parameter(
     *         name="date",
     *         in="query",
     *         required=true,
     *         description="Date in ISO 8601 format (YYYY-MM-DD)",
     *         @OA\Schema(type="string", format="date", example="2025-07-15")
     *     ),
     *     @OA\Response(
     *         response=200,
     *         description="List of showtimes (may be empty)",
     *         @OA\JsonContent(
     *             @OA\Property(
     *                 property="data",
     *                 type="array",
     *                 @OA\Items(
     *                     @OA\Property(property="showtime_id", type="string", format="uuid"),
     *                     @OA\Property(property="start_time", type="string", format="date-time"),
     *                     @OA\Property(property="ticket_price", type="string", example="3500.00")
     *                 )
     *             )
     *         )
     *     ),
     *     @OA\Response(response=404, description="Movie or hall not found"),
     *     @OA\Response(
     *         response=422,
     *         description="Invalid or missing date parameter – response includes an explicit empty data array",
     *         @OA\JsonContent(
     *             @OA\Property(property="data", type="array", @OA\Items()),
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
    public function showtimes(Request $request): JsonResponse
    {
        $movieId = $request->query('movieId');
        $hallId  = $request->query('hallId');
        $date    = $request->query('date');

        // date absent or not in ISO 8601 YYYY-MM-DD format:
        // return 422 with an explicitly empty result set in the response body.
        if (!$this->isValidIsoDate($date)) {
            return response()->json([
                'data'  => [],
                'error' => [
                    'code'     => 'VALIDATION_ERROR',
                    'category' => 'validation',
                    'message'  => 'The date must be a valid ISO 8601 date in the format YYYY-MM-DD.',
                    'details'  => ['date' => 'Must be a valid date in YYYY-MM-DD format.'],
                ],
            ], 422);
        }

        // movieId must exist.
        if (Movie::find($movieId) === null) {
            throw new NotFoundException('Movie not found.');
        }

        // hallId must exist.
        if (Hall::find($hallId) === null) {
            throw new NotFoundException('Hall not found.');
        }

        // Filter showtimes by movieId, hallId, and the date part of start_time.
        $showtimes = Showtime::where('movie_id', $movieId)
            ->where('hall_id', $hallId)
            ->whereDate('start_time', $date)
            ->orderBy('start_time')
            ->get();

        return ApiResponse::success(
            ShowtimeResource::collection($showtimes)->resolve()
        );
    }

    /**
     * Check whether a value is a valid ISO 8601 date string (YYYY-MM-DD).
     */
    private function isValidIsoDate(mixed $value): bool
    {
        if (!is_string($value) || $value === '') {
            return false;
        }

        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return false;
        }

        // Verify the date is actually calendar-valid (e.g. rejects 2025-13-01).
        [$year, $month, $day] = explode('-', $value);

        return checkdate((int) $month, (int) $day, (int) $year);
    }
}
