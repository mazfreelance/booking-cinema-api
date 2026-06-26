<?php

use App\Http\Controllers\BookingController;
use App\Http\Controllers\CinemaController;
use App\Http\Controllers\FnbController;
use App\Http\Controllers\LockController;
use App\Http\Controllers\MovieController;
use App\Http\Controllers\OrderController;
use App\Http\Controllers\RealtimeController;
use App\Http\Controllers\ReviewController;
use App\Http\Controllers\SearchController;
use App\Http\Controllers\SeatingPlanController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function () {
    Route::get('/movies', [MovieController::class, 'index']);
    Route::get('/movies/{movieId}', [MovieController::class, 'show']);
    Route::get('/movies/{movieId}/reviews', [ReviewController::class, 'index']);
    Route::get('/search', SearchController::class);

    // Catalog navigation: cinemas, halls, showtimes
    Route::get('/locations/{locationId}/cinemas', [CinemaController::class, 'cinemasByLocation']);
    Route::get('/cinemas/{cinemaId}/halls', [CinemaController::class, 'hallsByCinema']);
    Route::get('/showtimes', [CinemaController::class, 'showtimes']);

    // Seating plan
    Route::get('/showtimes/{showtimeId}/seating-plan', [SeatingPlanController::class, 'show']);

    // Realtime subscription: establish subscription + initial snapshot
    Route::post('/showtimes/{showtimeId}/subscribe', [RealtimeController::class, 'subscribe']);

    // Food and beverage catalog
    Route::get('/fnb', [FnbController::class, 'index']);

    // Booking retrieval is a public read keyed by the booking reference
    Route::get('/bookings/{bookingReference}', [BookingController::class, 'show']);

    // Customer-context endpoints: identity is resolved from the Authorization
    // bearer token and a missing/malformed context is rejected before any state
    // change. All other context still comes from path/query/body.
    Route::middleware('customer.context')->group(function () {
        // Seat locking
        Route::post('/showtimes/{showtimeId}/seats/{seatId}/lock', [LockController::class, 'acquire']);

        // Lock extend and release
        Route::post('/locks/{lockToken}/extend', [LockController::class, 'extend']);
        Route::delete('/locks/{lockToken}', [LockController::class, 'release']);

        // Order assembly and pricing
        Route::post('/orders', [OrderController::class, 'store']);

        // Simulated payment
        Route::post('/orders/{orderId}/payment', [OrderController::class, 'payment']);

        // Booking confirmation
        Route::post('/orders/{orderId}/confirm', [BookingController::class, 'confirm']);
    });
});
