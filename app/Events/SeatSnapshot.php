<?php

namespace App\Events;

use Illuminate\Broadcasting\Channel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Initial seat-status snapshot delivered when a Customer subscribes to a
 * showtime's seating plan.
 *
 * Broadcast on the `showtime.{showtimeId}` channel as the `snapshot` event,
 * carrying the current status of every seat in the showtime. Implements
 * ShouldBroadcastNow so the snapshot is dispatched synchronously and reaches
 * the subscriber within 1 second of the subscription being established.
 *
 */
class SeatSnapshot implements ShouldBroadcastNow
{
    use Dispatchable;
    use SerializesModels;

    /**
     * @param  string  $showtimeId  The showtime the snapshot belongs to.
     * @param  array<int, array{seat_id: string, status: string}>  $seats  Current status of every seat.
     */
    public function __construct(
        public readonly string $showtimeId,
        public readonly array  $seats,
    ) {}

    /**
     * Broadcast on the showtime-scoped channel.
     */
    public function broadcastOn(): Channel
    {
        return new Channel("showtime.{$this->showtimeId}");
    }

    /**
     * Event name on the client side.
     */
    public function broadcastAs(): string
    {
        return 'snapshot';
    }

    /**
     * @return array{seats: array<int, array{seat_id: string, status: string}>}
     */
    public function broadcastWith(): array
    {
        return [
            'seats' => $this->seats,
        ];
    }
}
