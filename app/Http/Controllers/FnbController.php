<?php

namespace App\Http\Controllers;

use App\Enums\FnbCategory;
use App\Http\Resources\FnbItemResource;
use App\Http\Responses\ApiResponse;
use App\Models\FnbItem;
use Illuminate\Http\JsonResponse;

class FnbController extends Controller
{
    /**
     * Return all available FNB items grouped into the three fixed catalog categories.
     *
     *
     * - Exactly three categories are always present, even when empty.
     * - Each item includes name, description, and price in NGN.
     * - On retrieval failure: return 503 with no catalog data at all.
     *
     * @OA\Get(
     *     path="/fnb",
     *     operationId="listFnbItems",
     *     summary="Browse the grouped food and beverage catalog",
     *     description="Returns all available FNB items grouped into exactly three fixed categories: Combo, Food/Snacks, and Beverages. Empty categories are included as empty collections. On retrieval failure, returns 503 with no catalog data.",
     *     tags={"Food & Beverages"},
     *     @OA\Response(
     *         response=200,
     *         description="Grouped FNB catalog",
     *         @OA\JsonContent(
     *             @OA\Property(
     *                 property="data",
     *                 type="object",
     *                 @OA\Property(
     *                     property="categories",
     *                     type="array",
     *                     @OA\Items(
     *                         @OA\Property(property="label", type="string", example="Combo"),
     *                         @OA\Property(
     *                             property="items",
     *                             type="array",
     *                             @OA\Items(
     *                                 @OA\Property(property="id", type="string", format="uuid", example="550e8400-e29b-41d4-a716-446655440000"),
     *                                 @OA\Property(property="name", type="string", example="Popcorn Combo"),
     *                                 @OA\Property(property="description", type="string", example="Large popcorn with a medium drink"),
     *                                 @OA\Property(property="price", type="string", example="2500.00")
     *                             )
     *                         )
     *                     )
     *                 )
     *             )
     *         )
     *     ),
     *     @OA\Response(
     *         response=503,
     *         description="Catalog retrieval failed — no catalog data returned",
     *         @OA\JsonContent(
     *             @OA\Property(
     *                 property="error",
     *                 type="object",
     *                 @OA\Property(property="code", type="string", example="SERVICE_UNAVAILABLE"),
     *                 @OA\Property(property="category", type="string", example="unavailable"),
     *                 @OA\Property(property="message", type="string", example="The catalog could not be retrieved"),
     *                 @OA\Property(property="details", type="object")
     *             )
     *         )
     *     )
     * )
     */
    public function index(): JsonResponse
    {
        try {
            $grouped = FnbItem::where('available', true)->get()
                ->groupBy(fn (FnbItem $item) => $item->category->value);

            // Build response ensuring all three categories are always present.
            $categories = array_map(
                fn (FnbCategory $cat) => [
                    'label' => $cat->value,
                    'items' => FnbItemResource::collection(
                        $grouped->get($cat->value, collect())
                    )->resolve(),
                ],
                FnbCategory::cases(),
            );

            return ApiResponse::success(['categories' => $categories]);
        } catch (\Throwable $e) {
            // return 503 with NO data field — only the error envelope.
            return ApiResponse::error(
                'SERVICE_UNAVAILABLE',
                'unavailable',
                'The catalog could not be retrieved',
            );
        }
    }
}
