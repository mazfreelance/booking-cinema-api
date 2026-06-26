<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Seat Lock TTL (seconds)
    |--------------------------------------------------------------------------
    |
    | The number of seconds a seat lock is held before it expires automatically.
    | The Redis key is set with this TTL in milliseconds.
    |
    */

    'lock_ttl_seconds' => env('SEAT_LOCK_TTL', 120),

    /*
    |--------------------------------------------------------------------------
    | Expiry Sweep Interval (seconds)
    |--------------------------------------------------------------------------
    |
    | The scheduler sweeps for expired locks every second. Expiry processing
    | must complete within 5 seconds of the TTL elapsing.
    |
    */

    'expiry_sweep_interval_seconds' => 1,

    /*
    |--------------------------------------------------------------------------
    | Service Charge (kobo)
    |--------------------------------------------------------------------------
    |
    | Applied to every order. Stored and computed in integer kobo to avoid
    | floating-point drift; formatted to 2 decimal places on output.
    |
    */

    'service_charge_kobo' => (int) env('SERVICE_CHARGE_KOBO', 10000), // ₦100.00

    /*
    |--------------------------------------------------------------------------
    | Simulated Payment Outcome
    |--------------------------------------------------------------------------
    |
    | Controls the payment simulation strategy (R12).
    |
    | "succeed"  — all payments succeed (default for dev/test)
    | "fail"     — all payments fail (useful for testing the failure path)
    | "random"   — 50/50 random outcome
    |
    */

    'payment_outcome' => env('PAYMENT_OUTCOME', 'succeed'),

    /*
    |--------------------------------------------------------------------------
    | Redis Lock Key Prefix
    |--------------------------------------------------------------------------
    |
    | Prefix for seat-lock keys stored in Redis.
    | Format: {prefix}{showtime_id}:{seat_id}
    |
    */

    'lock_key_prefix' => 'lock:',

    /*
    |--------------------------------------------------------------------------
    | Redis Expiry Index Key
    |--------------------------------------------------------------------------
    |
    | A Redis sorted set that indexes every active seat lock by its expiry
    | timestamp (epoch milliseconds). The per-second sweeper consults this
    | index to detect locks whose Lock_TTL has elapsed — even after the
    | underlying `lock:{showtime}:{seat}` key has been auto-evicted by Redis —
    | so the AVAILABLE transition is always broadcast.
    |
    | The key intentionally does NOT begin with the `lock:` prefix so it is
    | never matched by the `lock:*` token scan in LockService::findLockByToken().
    |
    */

    'lock_expiry_index_key' => 'cinema:lock-expiry-index',

    /*
    |--------------------------------------------------------------------------
    | Redis Lock Token Index Prefix
    |--------------------------------------------------------------------------
    |
    | Prefix for the direct token→lock index keys stored in Redis.
    | Each active lock writes a key `{prefix}{lock_token}` whose value is
    | "{showtime_id}:{seat_id}". This lets LockService::findLockByToken()
    | resolve a token to its seat with a single O(1) GET instead of an
    | unbounded SCAN over the keyspace. The entry is written on acquire(),
    | its TTL refreshed on extend(), and removed on release() and expiry.
    |
    */

    'lock_token_index_prefix' => 'lock-token:',

    /*
    |--------------------------------------------------------------------------
    | Expiry Sweep Window (seconds)
    |--------------------------------------------------------------------------
    |
    | How long a single invocation of the `locks:expire` command loops while
    | sweeping every second. Kept just under a minute so the once-per-minute
    | scheduler entry yields continuous per-second coverage without two
    | invocations overlapping.
    |
    */

    'expiry_sweep_window_seconds' => 59,

];
