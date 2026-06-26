<?php

namespace App\Services;

use App\Enums\SeatStatusEnum;
use App\Models\SeatStatus;
use Illuminate\Support\Facades\Redis;

/**
 * Builds the authoritative, live seat-status view for a showtime.
 *
 * The merge rule mirrors the seating-plan read (design.md – Catalog_Service, R5):
 * for each seat, the durable DB status is overlaid with live Redis LOCKED state.
 * If the Redis key `lock:{showtimeId}:{seatId}` exists the seat is LOCKED,
 * regardless of the DB value; otherwise the persisted DB status is used.
 *
 * This is the single source of truth reused by both the seating-plan endpoint
 * and the Realtime_Service subscription snapshot.
 *
 */
class SeatSnapshotService
{
    /**
     * Return the merged status for every seat in a showtime.
     *
     * @return array<int, array{seat_id: string, status: string}>
     */
    public function statusesFor(string $showtimeId): array
    {
        return SeatStatus::where('showtime_id', $showtimeId)
            ->get()
            ->map(fn (SeatStatus $seatStatus): array => [
                'seat_id' => $seatStatus->seat_id,
                'status'  => ($this->resolveRedisOverlay($showtimeId, $seatStatus->seat_id) ?? $seatStatus->status)->value,
            ])
            ->values()
            ->all();
    }

    /**
     * Return LOCKED when a Redis lock key exists for the seat, null otherwise.
     *
     * Redis key format: lock:{showtime_id}:{seat_id}. The key is set by the
     * Lock_Service via SET NX PX 120000 and expires automatically after 120s.
     * If Redis is unreachable we fall back gracefully to the DB status.
     */
    public function resolveRedisOverlay(string $showtimeId, string $seatId): ?SeatStatusEnum
    {
        try {
            return Redis::exists("lock:{$showtimeId}:{$seatId}")
                ? SeatStatusEnum::Locked
                : null;
        } catch (\Throwable) {
            return null;
        }
    }
}
