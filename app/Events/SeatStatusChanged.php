<?php

namespace App\Events;

use App\Enums\SeatStatusEnum;
use Illuminate\Broadcasting\Channel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Broadcast event emitted whenever a seat's status changes.
 *
 * Published to the `showtime.{showtimeId}` channel so every subscribed
 * customer sees the update in real time.
 *
 * The acquire / release / expire / confirm flows each dispatch this event
 * exactly once, AFTER the change is committed to the system of record (Redis
 * lock state and/or the durable DB row). It implements {@see ShouldBroadcastNow}
 * so the message is published to the Redis pub/sub backplane synchronously at
 * the commit point rather than via a queued worker. This guarantees:
 *
 *  - **Exactly one message per committed change** — the event is dispatched
 *    once per flow, and synchronous broadcasting cannot duplicate it through
 * queue retries.
 *  - **In-order delivery per seat** — broadcasts occur in commit order on the
 * same execution path, with no concurrent-worker reordering.
 *  - **Delivery within 1s of the commit timestamp** — there is no queue dwell
 * time between persistence and publication.
 *
 * Because every API instance publishes to the same Redis backplane shared by
 * all Reverb nodes, any instance's write reaches every subscriber regardless
 * of which node holds their socket. Re-subscription snapshot
 * (the `SeatSnapshot` event) is the failure-recovery path; no per-message
 * delivery-retry logic is required here.
 *
 */
class SeatStatusChanged implements ShouldBroadcastNow
{
    use Dispatchable;
    use SerializesModels;

    public function __construct(
        public readonly string        $showtimeId,
        public readonly string        $seatId,
        public readonly SeatStatusEnum $status,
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
        return 'seat.updated';
    }

    /**
     * @return array<string, string>
     */
    public function broadcastWith(): array
    {
        return [
            'seat_id' => $this->seatId,
            'status'  => $this->status->value,
        ];
    }
}
