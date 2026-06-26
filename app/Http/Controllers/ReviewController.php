<?php

namespace App\Http\Controllers;

use App\Exceptions\NotFoundException;
use App\Exceptions\ValidationException;
use App\Http\Resources\ReviewListResource;
use App\Http\Responses\ApiResponse;
use App\Models\Movie;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ReviewController extends Controller
{
    /**
     * Return the aggregate rating, breakdown, and paginated reviews for a movie.
     *
     *
     * - Returns aggregate rating (0.0–5.0, 1 decimal), total count, and
     * 1–5 star breakdown.
     * - Returns paginated, most-recent-first reviews; default page 20,
     * max page 100.
     * - Empty-review case: 0.0 / 0 / all-zero / empty list.
     * - 422 for malformed/missing movieId.
     * - 404 for well-formed-but-missing movieId.
     *
     * @OA\Get(
     *     path="/movies/{movieId}/reviews",
     *     operationId="listMovieReviews",
     *     summary="Get ratings and reviews for a movie",
     *     description="Returns the aggregate rating, total count, 1–5 star breakdown, and a paginated most-recent-first list of reviews for the given movie.",
     *     tags={"Catalog"},
     *     @OA\Parameter(
     *         name="movieId",
     *         in="path",
     *         required=true,
     *         description="UUID of the movie",
     *         @OA\Schema(type="string", format="uuid", example="550e8400-e29b-41d4-a716-446655440000")
     *     ),
     *     @OA\Parameter(
     *         name="page",
     *         in="query",
     *         required=false,
     *         description="Page number (1-based)",
     *         @OA\Schema(type="integer", minimum=1, default=1)
     *     ),
     *     @OA\Parameter(
     *         name="page_size",
     *         in="query",
     *         required=false,
     *         description="Number of reviews per page (1–100, default 20)",
     *         @OA\Schema(type="integer", minimum=1, maximum=100, default=20)
     *     ),
     *     @OA\Response(
     *         response=200,
     *         description="Reviews and aggregate data",
     *         @OA\JsonContent(
     *             @OA\Property(
     *                 property="data",
     *                 type="object",
     *                 @OA\Property(property="aggregate_rating", type="number", format="float", example=4.2),
     *                 @OA\Property(property="total_count", type="integer", example=15),
     *                 @OA\Property(
     *                     property="breakdown",
     *                     type="object",
     *                     @OA\Property(property="1", type="integer"),
     *                     @OA\Property(property="2", type="integer"),
     *                     @OA\Property(property="3", type="integer"),
     *                     @OA\Property(property="4", type="integer"),
     *                     @OA\Property(property="5", type="integer")
     *                 ),
     *                 @OA\Property(
     *                     property="reviews",
     *                     type="array",
     *                     @OA\Items(
     *                         @OA\Property(property="id", type="string", format="uuid"),
     *                         @OA\Property(property="title", type="string"),
     *                         @OA\Property(property="body", type="string"),
     *                         @OA\Property(property="stars", type="integer", minimum=1, maximum=5),
     *                         @OA\Property(property="created_at", type="string", format="date-time")
     *                     )
     *                 ),
     *                 @OA\Property(
     *                     property="pagination",
     *                     type="object",
     *                     @OA\Property(property="current_page", type="integer"),
     *                     @OA\Property(property="per_page", type="integer"),
     *                     @OA\Property(property="total", type="integer"),
     *                     @OA\Property(property="last_page", type="integer")
     *                 )
     *             )
     *         )
     *     ),
     *     @OA\Response(response=404, description="Movie not found"),
     *     @OA\Response(response=422, description="Malformed or missing movie ID")
     * )
     */
    public function index(Request $request, string $movieId): JsonResponse
    {
        if (!preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $movieId)) {
            throw new ValidationException('The movie ID must be a valid UUID.');
        }

        $movie = Movie::find($movieId);

        if ($movie === null) {
            throw new NotFoundException('Movie not found.');
        }

        $perPage = (int) $request->input('page_size', 20);
        $perPage = max(1, min(100, $perPage));

        $paginator = $movie->reviews()
            ->orderBy('created_at', 'desc')
            ->paginate($perPage, ['*'], 'page');

        // Build 1–5 star breakdown from all reviews (not just current page).
        $breakdownRaw = $movie->reviews()
            ->selectRaw('stars, COUNT(*) as cnt')
            ->groupBy('stars')
            ->pluck('cnt', 'stars');

        $breakdown = [];
        for ($star = 1; $star <= 5; $star++) {
            $breakdown[(string) $star] = (int) ($breakdownRaw[$star] ?? 0);
        }

        $totalCount = $paginator->total();

        if ($totalCount === 0) {
            $aggregateRating = 0.0;
        } else {
            $sum = 0;
            foreach ($breakdown as $star => $count) {
                $sum += (int) $star * $count;
            }
            $aggregateRating = round($sum / $totalCount, 1);
        }

        return ApiResponse::success([
            'aggregate_rating' => $aggregateRating,
            'total_count'      => $totalCount,
            'breakdown'        => $breakdown,
            'reviews'          => ReviewListResource::collection($paginator->items())->resolve(),
            'pagination'       => [
                'current_page' => $paginator->currentPage(),
                'per_page'     => $paginator->perPage(),
                'total'        => $paginator->total(),
                'last_page'    => $paginator->lastPage(),
            ],
        ]);
    }
}
