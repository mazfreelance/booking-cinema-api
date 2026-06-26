<?php

namespace App\Console\Commands;

use App\Services\LockService;
use Illuminate\Console\Command;

/**
 * Scheduled seat-lock TTL expiry sweeper.
 *
 * Detects seat locks whose 120-second Lock_TTL has elapsed and completes their
 * expiry processing: a currently-LOCKED seat is returned to AVAILABLE, its
 * Lock_Token is invalidated, and an AVAILABLE change is published for the
 * real-time broadcast. Durable BOOKED / UNAVAILABLE seats are left unchanged.
 *
 * The scheduler invokes this command once per minute (see routes/console.php).
 * Each invocation loops for just under a minute, sweeping every second, so
 * per-second coverage is achieved from a once-per-minute cron entry. Every
 * expiry is therefore processed well within the 5-second bound of.
 *
 * Pass --once to run a single sweep (used by tests and ad-hoc invocation).
 *
 */
class ExpireSeatLocksCommand extends Command
{
    /**
     * @var string
     */
    protected $signature = 'locks:expire {--once : Run a single sweep instead of looping for the full window}';

    /**
     * @var string
     */
    protected $description = 'Sweep expired seat locks, return LOCKED seats to AVAILABLE, invalidate tokens, and broadcast AVAILABLE.';

    public function handle(LockService $lockService): int
    {
        if ($this->option('once')) {
            $count = $lockService->sweepExpiredLocks();
            $this->info("Expiry sweep processed {$count} lock(s).");

            return self::SUCCESS;
        }

        $interval = max(1, (int) config('cinema-booking.expiry_sweep_interval_seconds', 1));
        $window   = max(1, (int) config('cinema-booking.expiry_sweep_window_seconds', 59));

        $endAt = microtime(true) + $window;
        $total = 0;

        do {
            $total += $lockService->sweepExpiredLocks();

            // Stop before the next iteration would run past the window so two
            // scheduled invocations never overlap.
            if (microtime(true) + $interval >= $endAt) {
                break;
            }

            sleep($interval);
        } while (microtime(true) < $endAt);

        $this->info("Expiry sweep loop processed {$total} lock(s) over the window.");

        return self::SUCCESS;
    }
}
