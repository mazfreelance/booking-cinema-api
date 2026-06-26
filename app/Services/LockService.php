<?php

namespace App\Services;

use App\Enums\SeatStatusEnum;
use App\Events\SeatStatusChanged;
use App\Exceptions\AuthorizationException;
use App\Exceptions\NotFoundException;
use App\Exceptions\ServiceUnavailableException;
use App\Models\SeatStatus;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;

/**
 * Lock_Service — seat-lock lifecycle management backed by Redis.
 *
 * Redis key format: lock:{showtime_id}:{seat_id}
 * Value (JSON):     {"customer_id": "...", "lock_token": "...", "showtime_id": "...", "seat_id": "..."}
 * TTL:              120,000 ms (config: cinema-booking.lock_ttl_seconds)
 *
 */
class LockService
{
    /**
     * Acquire a seat lock atomically via SET NX PX.
     *
     * Returns an array on success: ['lock_token' => '...', 'expires_in' => 120]
     * Returns a string error code on failure: 'SEAT_ALREADY_LOCKED' | 'SEAT_ALREADY_BOOKED' | 'SEAT_UNAVAILABLE'
     *
     * @return array{lock_token: string, expires_in: int}|string
     * @throws ServiceUnavailableException when Redis is unreachable
     */
    public function acquire(string $showtimeId, string $seatId, string $customerId): array|string
    {
        $key       = $this->lockKey($showtimeId, $seatId);
        $lockToken = (string) Str::uuid();
        $ttlMs     = $this->ttlMs();

        $value = json_encode([
            'customer_id'  => $customerId,
            'lock_token'   => $lockToken,
            'showtime_id'  => $showtimeId,
            'seat_id'      => $seatId,
        ]);

        try {
            // Atomic SET key value NX PX <ttl-ms> — only one caller can win.
            $result = Redis::set($key, $value, 'NX', 'PX', $ttlMs);
        } catch (\Throwable $e) {
            throw new ServiceUnavailableException(
                'The lock service is temporarily unavailable. Please try again.',
                ['reason' => 'Redis connection failed'],
            );
        }

        if ($result !== null && $result !== false) {
            // SET NX succeeded — we own the lock.
            // Register the lock in the expiry index so the sweeper can detect
            // its TTL elapsing and broadcast AVAILABLE.
            $this->indexExpiry($showtimeId, $seatId);

            // Maintain a direct token→lock index so the token can be resolved
            // with a single GET (no SCAN). It carries the same TTL as the lock
            // so it self-expires, and is refreshed on extend / removed on release.
            $this->indexToken($lockToken, $showtimeId, $seatId);

            return [
                'lock_token' => $lockToken,
                'expires_in' => $this->ttlSeconds(),
            ];
        }

        // SET NX failed — inspect current state to return the right conflict reason.
        return $this->conflictReason($showtimeId, $seatId);
    }

    /**
     * Retrieve the parsed lock payload from Redis, or null if no lock exists.
     *
     * @return array{customer_id: string, lock_token: string}|null
     */
    public function getLockPayload(string $showtimeId, string $seatId): ?array
    {
        try {
            $raw = Redis::get($this->lockKey($showtimeId, $seatId));
        } catch (\Throwable) {
            return null;
        }

        if ($raw === null || $raw === false) {
            return null;
        }

        $decoded = json_decode((string) $raw, true);

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * Check whether a Redis lock key exists for the given seat.
     */
    public function isLocked(string $showtimeId, string $seatId): bool
    {
        try {
            return (bool) Redis::exists($this->lockKey($showtimeId, $seatId));
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Delete the Redis lock key for a seat.
     */
    public function deleteLock(string $showtimeId, string $seatId): void
    {
        try {
            Redis::del($this->lockKey($showtimeId, $seatId));
        } catch (\Throwable) {
            // Best-effort delete.
        }
    }

    /**
     * Build the Redis key for a seat lock.
     */
    public function lockKey(string $showtimeId, string $seatId): string
    {
        $prefix = config('cinema-booking.lock_key_prefix', 'lock:');

        return "{$prefix}{$showtimeId}:{$seatId}";
    }

    /**
     * Extend an active lock's TTL by resetting it to 120,000 ms from now.
     *
     * Validates that the lock token exists and belongs to the requesting customer.
     * Uses Redis PEXPIRE to reset the TTL atomically.
     *
     * @throws NotFoundException when the token does not match any active lock
     * @throws AuthorizationException   when the token is owned by a different customer
     *
     */
    public function extend(string $lockToken, string $customerId): void
    {
        $payload = $this->findLockByToken($lockToken);

        if ($payload === null) {
            // Unknown or expired token — 404, no side effects.
            throw new NotFoundException(
                'The lock token does not match any active seat lock.',
                ['lock_token' => $lockToken],
            );
        }

        if ($payload['customer_id'] !== $customerId) {
            // Token belongs to a different customer.
            throw new AuthorizationException(
                'The lock token does not belong to the requesting customer.',
                ['lock_token' => $lockToken],
            );
        }

        // Reset TTL to 120,000 ms from now.
        try {
            Redis::pexpire(
                $this->lockKey($payload['showtime_id'], $payload['seat_id']),
                $this->ttlMs(),
            );
        } catch (\Throwable $e) {
            throw new ServiceUnavailableException(
                'The lock service is temporarily unavailable. Please try again.',
                ['reason' => 'Redis connection failed'],
            );
        }

        // Keep the expiry index aligned with the refreshed TTL so the sweeper
        // does not treat the extended lock as expired.
        $this->indexExpiry($payload['showtime_id'], $payload['seat_id']);

        // Keep the token index TTL aligned with the refreshed lock so it does
        // not expire before the lock it points to.
        $this->indexToken($lockToken, $payload['showtime_id'], $payload['seat_id']);
    }

    /**
     * Release an active lock owned by the requesting customer.
     *
     * Deletes the Redis key and sets the durable seat status to AVAILABLE.
     * Returns an array with the released seat_id and status.
     *
     * @return array{seat_id: string, status: string}
     *
     * @throws NotFoundException when the token does not match any active lock
     * @throws AuthorizationException when the token is owned by a different customer
     *
     */
    public function release(string $lockToken, string $customerId): array
    {
        $payload = $this->findLockByToken($lockToken);

        if ($payload === null) {
            // Unknown or expired token — 404, no side effects.
            throw new NotFoundException(
                'The lock token does not match any active seat lock.',
                ['lock_token' => $lockToken],
            );
        }

        if ($payload['customer_id'] !== $customerId) {
            // Token belongs to a different customer — 403, seat unchanged.
            throw new AuthorizationException(
                'The lock token does not belong to the requesting customer.',
                ['lock_token' => $lockToken],
            );
        }

        $showtimeId = $payload['showtime_id'];
        $seatId     = $payload['seat_id'];

        // Delete the Redis key first.
        try {
            Redis::del($this->lockKey($showtimeId, $seatId));
        } catch (\Throwable $e) {
            throw new ServiceUnavailableException(
                'The lock service is temporarily unavailable. Please try again.',
                ['reason' => 'Redis connection failed'],
            );
        }

        // Remove the lock from the expiry index — it has been released
        // explicitly, so the sweeper must not later re-broadcast it.
        $this->removeFromExpiryIndex($showtimeId, $seatId);

        // Remove the token index entry so the released token can no longer
        // resolve to a seat.
        $this->removeTokenIndex($lockToken);

        // Set durable seat status to AVAILABLE.
        SeatStatus::where('showtime_id', $showtimeId)
            ->where('seat_id', $seatId)
            ->update([
                'status'     => SeatStatusEnum::Available,
                'updated_at' => now(),
            ]);

        return [
            'seat_id'     => $seatId,
            'showtime_id' => $showtimeId,
            'status'      => SeatStatusEnum::Available->value,
        ];
    }

    /**
     * Resolve a lock_token to its lock payload.
     *
     * Primary path: the direct token index ({prefix}{lock_token} →
     * "{showtime_id}:{seat_id}") written on acquire() and removed on
     * release()/expiry, so a single GET locates the seat — no SCAN over the
     * keyspace.
     *
     * Fallback path: for locks created outside acquire() (no index entry), a
     * bounded SCAN over the lock keyspace resolves the token. The SCAN applies
     * the configured Redis key prefix to the MATCH pattern and strips it from
     * returned keys before reading them, so values are found reliably.
     *
     * The authoritative payload is always read from the lock key itself; if that
     * key is gone (the lock has expired or been invalidated) the token is treated
     * as unknown (404).
     *
     * @return array{customer_id: string, lock_token: string, showtime_id: string, seat_id: string}|null
     */
    public function findLockByToken(string $lockToken): ?array
    {
        if ($lockToken === '') {
            return null;
        }

        try {
            $location = Redis::get($this->tokenIndexKey($lockToken));

            if (is_string($location) && $location !== '') {
                $payload = $this->resolveLockAtLocation($location, $lockToken);

                if ($payload !== null) {
                    return $payload;
                }
            }

            // No (valid) index entry — fall back to a bounded, prefix-aware SCAN.
            return $this->scanLockByToken($lockToken);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Read and validate the lock payload for a "{showtime_id}:{seat_id}" location,
     * confirming it still carries the expected token. Returns null when the lock
     * key is gone or the token no longer matches.
     *
     * @return array{customer_id: string, lock_token: string, showtime_id: string, seat_id: string}|null
     */
    private function resolveLockAtLocation(string $location, string $lockToken): ?array
    {
        $parts = explode(':', $location, 2);

        if (count($parts) !== 2 || $parts[0] === '' || $parts[1] === '') {
            return null;
        }

        [$showtimeId, $seatId] = $parts;

        $raw = Redis::get($this->lockKey($showtimeId, $seatId));

        if ($raw === null || $raw === false) {
            return null;
        }

        $decoded = json_decode((string) $raw, true);

        if (
            is_array($decoded)
            && isset($decoded['lock_token'])
            && $decoded['lock_token'] === $lockToken
        ) {
            return $decoded;
        }

        return null;
    }

    /**
     * Bounded SCAN fallback that resolves a token by iterating the lock keyspace.
     *
     * predis does not prefix the SCAN MATCH pattern automatically, so the
     * configured Redis key prefix is prepended here; and because SCAN returns
     * fully-prefixed keys while Redis::get() re-applies the prefix, the prefix is
     * stripped from each returned key before it is read (otherwise the value is
     * double-prefixed and never found).
     *
     * @return array{customer_id: string, lock_token: string, showtime_id: string, seat_id: string}|null
     */
    private function scanLockByToken(string $lockToken): ?array
    {
        $redisPrefix = (string) config('database.redis.options.prefix', '');
        $lockPrefix  = (string) config('cinema-booking.lock_key_prefix', 'lock:');
        $pattern     = "{$redisPrefix}{$lockPrefix}*";
        $cursor      = '0';

        do {
            [$cursor, $keys] = Redis::scan($cursor, 'MATCH', $pattern, 'COUNT', 100);
            $cursor = (string) $cursor;

            foreach ($keys as $key) {
                $key = (string) $key;

                // Strip the client prefix so Redis::get() does not double-prefix.
                if ($redisPrefix !== '' && str_starts_with($key, $redisPrefix)) {
                    $key = substr($key, strlen($redisPrefix));
                }

                $raw = Redis::get($key);

                if ($raw === null || $raw === false) {
                    continue;
                }

                $decoded = json_decode((string) $raw, true);

                if (
                    is_array($decoded)
                    && isset($decoded['lock_token'])
                    && $decoded['lock_token'] === $lockToken
                ) {
                    return $decoded;
                }
            }
        } while ($cursor !== '0' && $cursor !== 0);

        return null;
    }

    // -------------------------------------------------------------------------
    // TTL expiry sweeper
    // -------------------------------------------------------------------------

    /**
     * Sweep every seat lock whose Lock_TTL has elapsed and complete its expiry
     * processing.
     *
     * For each expired lock the method:
     *   - transitions the seat to AVAILABLE **only if it is currently LOCKED**,
     * leaving durable BOOKED / UNAVAILABLE seats unchanged;
     *   - invalidates the associated Lock_Token by deleting the Redis key, so any
     * subsequent use of the token is treated as non-existent;
     *   - publishes an AVAILABLE seat-status change for the real-time broadcast
     *.
     *
     * Expiry is driven by a Redis sorted-set index keyed on each lock's expiry
     * timestamp. The index survives the auto-eviction of the `lock:` key, so a
     * silently expired lock is still detected and broadcast within the bounded
     * window. A lock extended after this sweep started (its score pushed
     * into the future) is skipped.
     *
     * @param  int|null  $nowMs  Current epoch milliseconds; defaults to now().
     *                           Injectable so a controllable clock can drive expiry in tests.
     * @return int The number of expired locks processed.
     *
     */
    public function sweepExpiredLocks(?int $nowMs = null): int
    {
        $nowMs    = $nowMs ?? $this->nowMs();
        $indexKey = $this->expiryIndexKey();

        try {
            $expiredMembers = Redis::zrangebyscore($indexKey, '-inf', (string) $nowMs);
        } catch (\Throwable) {
            // Redis unavailable — nothing to sweep this cycle.
            return 0;
        }

        if (empty($expiredMembers)) {
            return 0;
        }

        $processed = 0;

        foreach ($expiredMembers as $member) {
            $member = (string) $member;

            // Re-check the score: the lock may have been extended between the
            // range query and now, pushing its expiry into the future.
            try {
                $score = Redis::zscore($indexKey, $member);
            } catch (\Throwable) {
                $score = null;
            }

            if ($score !== null && (int) $score > $nowMs) {
                continue;
            }

            $this->processExpiredLock($member);

            try {
                Redis::zrem($indexKey, $member);
            } catch (\Throwable) {
                // Best-effort; a stale index entry is reconciled on the next sweep.
            }

            $processed++;
        }

        return $processed;
    }

    /**
     * Complete expiry processing for a single `{showtime_id}:{seat_id}` index member.
     */
    private function processExpiredLock(string $member): void
    {
        $parts = explode(':', $member, 2);

        if (count($parts) !== 2 || $parts[0] === '' || $parts[1] === '') {
            return;
        }

        [$showtimeId, $seatId] = $parts;

        // Read the lock payload (if the key is still present) so we can also
        // invalidate the token index entry pointing at this seat.
        $payload    = $this->getLockPayload($showtimeId, $seatId);
        $lockToken  = is_array($payload) && isset($payload['lock_token'])
            ? (string) $payload['lock_token']
            : null;

        $seatStatus = SeatStatus::where('showtime_id', $showtimeId)
            ->where('seat_id', $seatId)
            ->first();

        // durable BOOKED / UNAVAILABLE seats are NOT reverted. Drop any
        // stale lock key, but make no status change and emit no AVAILABLE event.
        if (
            $seatStatus !== null
            && in_array($seatStatus->status, [SeatStatusEnum::Booked, SeatStatusEnum::Unavailable], true)
        ) {
            $this->deleteLock($showtimeId, $seatId);
            $this->removeTokenIndex($lockToken);

            return;
        }

        // invalidate the Lock_Token by removing the Redis key. After this,
        // findLockByToken() can no longer resolve the token (treated as 404).
        $this->deleteLock($showtimeId, $seatId);
        $this->removeTokenIndex($lockToken);

        // / transition a LOCKED seat to AVAILABLE durably.
        if ($seatStatus !== null && $seatStatus->status !== SeatStatusEnum::Available) {
            $seatStatus->status     = SeatStatusEnum::Available;
            $seatStatus->updated_at = now();
            $seatStatus->save();
        }

        // publish the AVAILABLE transition so subscribers see the seat free up.
        SeatStatusChanged::dispatch($showtimeId, $seatId, SeatStatusEnum::Available);
    }

    // -------------------------------------------------------------------------
    // Private helpers
    // -------------------------------------------------------------------------

    /**
     * Determine the conflict reason for a failed lock attempt.
     * Checks the Redis key first (another holder's lock), then falls back to
     * the durable DB seat_status row.
     */
    private function conflictReason(string $showtimeId, string $seatId): string
    {
        // If the Redis key still exists it means another customer holds the lock.
        // isLocked() is already wrapped in try/catch and returns false on Redis error.
        if ($this->isLocked($showtimeId, $seatId)) {
            return 'SEAT_ALREADY_LOCKED';
        }

        // The lock key is gone — check the durable DB status.
        $seatStatus = SeatStatus::where('showtime_id', $showtimeId)
            ->where('seat_id', $seatId)
            ->first();

        if ($seatStatus === null) {
            // Seat/showtime combination not found — treat as unavailable.
            return 'SEAT_UNAVAILABLE';
        }

        return match ($seatStatus->status) {
            SeatStatusEnum::Booked => 'SEAT_ALREADY_BOOKED', //
            SeatStatusEnum::Unavailable => 'SEAT_UNAVAILABLE', //
            SeatStatusEnum::Locked => 'SEAT_ALREADY_LOCKED', // (DB fallback)
            default                     => 'SEAT_ALREADY_LOCKED',
        };
    }

    private function ttlMs(): int
    {
        return $this->ttlSeconds() * 1000;
    }

    private function ttlSeconds(): int
    {
        return (int) config('cinema-booking.lock_ttl_seconds', 120);
    }

    /**
     * Record / refresh a lock's expiry timestamp in the sorted-set index.
     * Score = current epoch ms + Lock_TTL; ZADD updates the score if present.
     */
    private function indexExpiry(string $showtimeId, string $seatId): void
    {
        try {
            Redis::zadd(
                $this->expiryIndexKey(),
                $this->nowMs() + $this->ttlMs(),
                $this->indexMember($showtimeId, $seatId),
            );
        } catch (\Throwable) {
            // Best-effort: a missing index entry only delays the broadcast, which
            // the next sweep reconciles; correctness of acquire is unaffected.
        }
    }

    /**
     * Remove a lock from the expiry index (used on explicit release).
     */
    private function removeFromExpiryIndex(string $showtimeId, string $seatId): void
    {
        try {
            Redis::zrem($this->expiryIndexKey(), $this->indexMember($showtimeId, $seatId));
        } catch (\Throwable) {
            // Best-effort.
        }
    }

    /**
     * Write / refresh the direct token→lock index entry for a lock.
     * Value = "{showtime_id}:{seat_id}"; TTL mirrors the lock so it self-expires.
     */
    private function indexToken(string $lockToken, string $showtimeId, string $seatId): void
    {
        try {
            Redis::set(
                $this->tokenIndexKey($lockToken),
                $this->indexMember($showtimeId, $seatId),
                'PX',
                $this->ttlMs(),
            );
        } catch (\Throwable) {
            // Best-effort: a missing token index only affects token resolution,
            // which the next acquire reconciles; acquire correctness is unaffected.
        }
    }

    /**
     * Remove a token→lock index entry (used on release and expiry).
     */
    private function removeTokenIndex(?string $lockToken): void
    {
        if ($lockToken === null || $lockToken === '') {
            return;
        }

        try {
            Redis::del($this->tokenIndexKey($lockToken));
        } catch (\Throwable) {
            // Best-effort.
        }
    }

    /**
     * Build the Redis key for the direct token→lock index entry.
     */
    private function tokenIndexKey(string $lockToken): string
    {
        $prefix = config('cinema-booking.lock_token_index_prefix', 'lock-token:');

        return "{$prefix}{$lockToken}";
    }

    /**
     * The sorted-set member encoding a locked seat: "{showtime_id}:{seat_id}".
     * Both identifiers are UUIDs (no colons), so a single split recovers them.
     */
    private function indexMember(string $showtimeId, string $seatId): string
    {
        return "{$showtimeId}:{$seatId}";
    }

    private function expiryIndexKey(): string
    {
        return (string) config('cinema-booking.lock_expiry_index_key', 'cinema:lock-expiry-index');
    }

    /**
     * Current time as epoch milliseconds, derived from the application clock so a
     * controllable clock can deterministically drive expiry in tests.
     */
    private function nowMs(): int
    {
        return (int) now()->format('Uv');
    }
}
