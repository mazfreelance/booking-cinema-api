<?php

namespace App\Http\Controllers;

/**
 * @OA\Info(
 *     title="Cinema Booking API",
 *     version="1.0.0",
 *     description="Backend API for the online Cinema Booking application."
 * )
 *
 * @OA\Server(
 *     url="/api/v1",
 *     description="API v1"
 * )
 *
 * @OA\SecurityScheme(
 *     securityScheme="bearerAuth",
 *     type="http",
 *     scheme="bearer",
 *     bearerFormat="Opaque",
 *     description="Customer identity is resolved from the Authorization bearer token. Provide the token as: Bearer &lt;token&gt;."
 * )
 *
 * @OA\Tag(name="Catalog", description="Movies, reviews, search, cinemas, halls, and showtimes")
 * @OA\Tag(name="Food & Beverages", description="Food and beverage catalog")
 */
abstract class Controller
{
    //
}
