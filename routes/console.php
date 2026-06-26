<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

/*
|--------------------------------------------------------------------------
| Artisan Commands
|--------------------------------------------------------------------------
*/

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote')->hourly();

/*
|--------------------------------------------------------------------------
| Scheduled Tasks
|--------------------------------------------------------------------------
|
| The scheduler is invoked every minute by the system cron:
|
|   * * * * * cd /path-to-app && php artisan schedule:run >> /dev/null 2>&1
|
| stateless; scheduler is shared-state work.
|
| Note: the per-second seat-lock TTL expiry sweeper is registered in
| task 11.1 (App\Console\Commands\ExpireSeatLocksCommand), scheduled to
| run every minute here and looping internally with a 1-second interval.
|
*/

// The per-second expiry sweeper. The command loops for just
// under a minute sweeping every second, so the once-per-minute scheduler entry
// yields continuous per-second coverage. withoutOverlapping() prevents two
// invocations from running concurrently.
Schedule::command('locks:expire')->everyMinute()->withoutOverlapping();
