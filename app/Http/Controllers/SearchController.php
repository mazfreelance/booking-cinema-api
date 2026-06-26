<?php

namespace App\Http\Controllers;

use App\Exceptions\ValidationException;
use App\Http\Resources\SearchHallResource;
use App\Http\Resources\SearchMovieResource;
use App\Http\Responses\ApiResponse;
use App\Models\Hall;
use App\Models\Movie;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SearchController extends Controller
{
    /**
     * Case-insensitive substring search across movies or halls.
     *
     *
     * - Validates `type` ∈ {movies, halls} and `q` of 1–100 characters.
     * - Returns case-insensitive substring matches for movie titles or hall names.
     * - Returns an empty result set with a success response when nothing matches.
     * - Paginates at most 50 records per page with total-count metadata.
     *
     * @OA\Get(
     *     path="/search",
     *     operationId="search",
     *     summary="Search movies or halls",
     *     description="Case-insensitive substring search across movie titles or hall names. Returns at most 50 records per page with total-count metadata.",
     *     tags={"Catalog"},
     *     @OA\Parameter(
     *         name="type",
     *         in="query",
     *         required=true,
     *         description="Entity type to search: movies or halls",
     *         @OA\Schema(type="string", enum={"movies","halls"})
     *     ),
     *     @OA\Parameter(
     *         name="q",
     *         in="query",
     *         required=true,
     *         description="Search query (1–100 characters)",
     *         @OA\Schema(type="string", minLength=1, maxLength=100)
     *     ),
     *     @OA\Parameter(
     *         name="page",
     *         in="query",
     *         required=false,
     *         description="Page number (1-based, default 1)",
     *         @OA\Schema(type="integer", minimum=1, default=1)
     *     ),
     *     @OA\Response(
     *         response=200,
     *         description="Search results",
     *         @OA\JsonContent(
     *             @OA\Property(property="data", type="array", @OA\Items(type="object")),
     *             @OA\Property(
     *                 property="meta",
     *                 type="object",
     *                 @OA\Property(property="total", type="integer"),
     *                 @OA\Property(property="per_page", type="integer", example=50),
     *                 @OA\Property(property="current_page", type="integer"),
     *                 @OA\Property(property="last_page", type="integer")
     *             )
     *         )
     *     ),
     *     @OA\Response(response=422, description="Validation error – invalid type, empty query, or query > 100 chars")
     * )
     */
    public function __invoke(Request $request): JsonResponse
    {
        $type = $request->query('type', '');
        $q    = $request->query('q', null);

        // Validate type.
        if (!in_array($type, ['movies', 'halls'], true)) {
            throw new ValidationException(
                'The type must be one of: movies, halls.',
                ['type' => 'Must be "movies" or "halls".'],
            );
        }

        // Validate q: must be present and 1–100 characters.
        if ($q === null || $q === '') {
            throw new ValidationException(
                'The search query must be between 1 and 100 characters.',
                ['q' => 'Query is required and must be at least 1 character.'],
            );
        }

        if (mb_strlen($q) > 100) {
            throw new ValidationException(
                'The search query must be between 1 and 100 characters.',
                ['q' => 'Query must not exceed 100 characters.'],
            );
        }

        $page = max(1, (int) $request->query('page', 1));

        if ($type === 'movies') {
            $paginator = Movie::whereRaw('LOWER(title) LIKE ?', ['%' . mb_strtolower($q) . '%'])
                ->orderBy('title')
                ->paginate(50, ['*'], 'page', $page);

            $data = SearchMovieResource::collection($paginator->items())->resolve();
        } else {
            $paginator = Hall::whereRaw('LOWER(name) LIKE ?', ['%' . mb_strtolower($q) . '%'])
                ->orderBy('name')
                ->paginate(50, ['*'], 'page', $page);

            $data = SearchHallResource::collection($paginator->items())->resolve();
        }

        return ApiResponse::success($data, 200, [
            'total'        => $paginator->total(),
            'per_page'     => $paginator->perPage(),
            'current_page' => $paginator->currentPage(),
            'last_page'    => $paginator->lastPage(),
        ]);
    }
}
