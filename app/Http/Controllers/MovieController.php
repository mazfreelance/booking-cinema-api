<?php

namespace App\Http\Controllers;

use App\Enums\MovieCategory;
use App\Exceptions\NotFoundException;
use App\Exceptions\ValidationException;
use App\Http\Resources\MovieDetailResource;
use App\Http\Resources\MovieListResource;
use App\Http\Responses\ApiResponse;
use App\Models\Movie;
use Illuminate\Http\JsonResponse;

class MovieController extends Controller
{
    /**
     * Return all movies grouped into the three fixed catalog categories.
     *
     *
     * - Exactly three categories are always present, even when empty.
     * - Each movie entry includes id, title, and poster_ref.
     *
     * @OA\Get(
     *     path="/movies",
     *     operationId="listMovies",
     *     summary="Browse the grouped movie catalog",
     *     description="Returns all movies grouped into exactly three fixed categories: New Releases, Popular in cinemas, and Recommended for you. Empty categories are included as empty collections.",
     *     tags={"Catalog"},
     *     @OA\Response(
     *         response=200,
     *         description="Grouped movie catalog",
     *         @OA\JsonContent(
     *             @OA\Property(
     *                 property="data",
     *                 type="object",
     *                 @OA\Property(
     *                     property="categories",
     *                     type="array",
     *                     @OA\Items(
     *                         @OA\Property(property="label", type="string", example="New Releases"),
     *                         @OA\Property(
     *                             property="movies",
     *                             type="array",
     *                             @OA\Items(
     *                                 @OA\Property(property="id", type="string", format="uuid", example="550e8400-e29b-41d4-a716-446655440000"),
     *                                 @OA\Property(property="title", type="string", example="The Grand Illusion"),
     *                                 @OA\Property(property="poster_ref", type="string", example="https://example.com/poster.jpg")
     *                             )
     *                         )
     *                     )
     *                 )
     *             )
     *         )
     *     )
     * )
     */
    public function index(): JsonResponse
    {
        // Fetch all movies, grouped by their category enum value.
        $grouped = Movie::all()->groupBy(fn (Movie $m) => $m->category->value);

        // Build the response ensuring all three categories are always present.
        $categories = array_map(
            fn (MovieCategory $cat) => [
                'label'  => $cat->value,
                'movies' => MovieListResource::collection(
                    $grouped->get($cat->value, collect())
                )->resolve(),
            ],
            MovieCategory::cases(),
        );

        return ApiResponse::success(['categories' => $categories]);
    }

    /**
     * Return full detail for a single movie.
     *
     *
     * - Returns all detail fields for the movie.
     * - Returns 404 for a well-formed UUID that does not match any movie.
     * - Returns 422 for a missing or malformed movieId.
     *
     * @OA\Get(
     *     path="/movies/{movieId}",
     *     operationId="getMovieDetail",
     *     summary="Get full movie detail",
     *     description="Returns the full detail of a single movie including genres, release date, age rating, duration, rating, reviews, trailer, synopsis, cast, director and writers.",
     *     tags={"Catalog"},
     *     @OA\Parameter(
     *         name="movieId",
     *         in="path",
     *         required=true,
     *         description="UUID of the movie",
     *         @OA\Schema(type="string", format="uuid", example="550e8400-e29b-41d4-a716-446655440000")
     *     ),
     *     @OA\Response(
     *         response=200,
     *         description="Movie detail",
     *         @OA\JsonContent(
     *             @OA\Property(
     *                 property="data",
     *                 type="object",
     *                 @OA\Property(property="id", type="string", format="uuid"),
     *                 @OA\Property(property="title", type="string"),
     *                 @OA\Property(property="genres", type="array", @OA\Items(type="string")),
     *                 @OA\Property(property="release_date", type="string", format="date"),
     *                 @OA\Property(property="age_rating", type="string"),
     *                 @OA\Property(property="duration_minutes", type="integer"),
     *                 @OA\Property(property="aggregate_rating", type="number", format="float"),
     *                 @OA\Property(property="review_count", type="integer"),
     *                 @OA\Property(property="trailer_ref", type="string"),
     *                 @OA\Property(property="synopsis", type="string"),
     *                 @OA\Property(property="cast", type="array", @OA\Items(type="string")),
     *                 @OA\Property(property="director", type="string"),
     *                 @OA\Property(property="writers", type="array", @OA\Items(type="string"))
     *             )
     *         )
     *     ),
     *     @OA\Response(response=404, description="Movie not found"),
     *     @OA\Response(response=422, description="Malformed or missing movie ID")
     * )
     */
    public function show(string $movieId): JsonResponse
    {
        if (!preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $movieId)) {
            throw new ValidationException('The movie ID must be a valid UUID.');
        }

        $movie = Movie::find($movieId);

        if ($movie === null) {
            throw new NotFoundException('Movie not found.');
        }

        return ApiResponse::success(new MovieDetailResource($movie));
    }
}
