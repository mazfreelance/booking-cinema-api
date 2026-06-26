<?php

use App\Models\Showtime;
use Illuminate\Support\Facades\Broadcast;

Broadcast::channel('App.Models.User.{id}', function ($user, $id) {
    return (int) $user->id === (int) $id;
});

/*
|--------------------------------------------------------------------------
| Realtime_Service — seat-status subscription channel
|--------------------------------------------------------------------------
|
| Customers subscribe to a per-showtime channel keyed by showtime id to
| receive the initial snapshot and live seat.updated events. Authorization
| succeeds only when the showtime exists; a request for an unknown showtime
| is rejected so no partial subscription is ever registered.
|
*/
Broadcast::channel('showtime.{showtimeId}', function ($user, string $showtimeId): bool {
    return Showtime::whereKey($showtimeId)->exists();
});
