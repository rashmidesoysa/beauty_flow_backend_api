<?php

use Illuminate\Support\Facades\Schedule;

/*
| Automated business processes. Run the scheduler with a cron entry:
|   * * * * * cd /path/to/beauty_flow_backend_api && php artisan schedule:run >> /dev/null 2>&1
| (on Windows use Task Scheduler, or `php artisan schedule:work` during development)
*/

// Expiry write-off + low-stock + 30-day expiry alerts
Schedule::command('inventory:check')->dailyAt('06:00')->withoutOverlapping()->onOneServer();

// Weekly automated reconciliation (auto-corrects drift and logs it in the ledger)
Schedule::command('inventory:reconcile --fix')->weeklyOn(0, '02:00')->withoutOverlapping()->onOneServer();

// House-keeping
Schedule::command('sanctum:prune-expired --hours=24')->daily();
Schedule::command('queue:prune-failed --hours=168')->daily();
