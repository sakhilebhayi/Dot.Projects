<?php

use App\Console\Commands\BackupPostgresDatabase;
use App\Http\Controllers\SchedulerProbeController;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Dot.Projects scheduled tasks
Schedule::command('projects:check-milestones-due')->dailyAt('07:00');
// Dated automation rules and waits (R-34 P9b); the sweep itself only acts 07:00 to 19:00 SAST.
Schedule::command('automations:sweep')->hourlyAt(5)->withoutOverlapping(30)->onOneServer();

// Business workspace W4: each linked company's waiting project work goes to its InfoDot workspace (nothing while Dot Connect is off).
Schedule::command('projects:report-activity')->hourlyAt(15)->withoutOverlapping(30)->onOneServer();
// Calls to other Dot platforms (R-34 P11a): the outbox is sent every minute and pruned nightly. Overlap locks expire
// (EA-2, I-03): Laravel's default is 24 hours, so one killed run would have stopped every email for a day.
Schedule::command('integrations:deliver')->everyMinute()->withoutOverlapping(10)->onOneServer();
Schedule::command('integrations:deliver --prune')->dailyAt('03:15')->onOneServer();
// Each linked business's daily numbers for Dot.Analytics (R-34 P11c), queued for the outbox to send.
Schedule::command('integrations:analytics-snapshots')->dailyAt('04:30')->withoutOverlapping(60)->onOneServer();
// Each business's retention choices (R-34 P12b), after the 02:45 backup has taken the night's copy.
Schedule::command('data:prune')->dailyAt('03:30')->withoutOverlapping(60)->onOneServer();

// Liveness of the platform itself. /up/scheduler reports this heartbeat's
// age and answers 503 once it is older than
// SchedulerProbeController::SCHEDULER_STALE_SECONDS; the Scheduler Watchdog
// workflow turns that into a failed (emailed) run every 15 minutes, and the
// Guardian's scheduler check reads the same key.
Schedule::call(fn () => Cache::forever(SchedulerProbeController::SCHEDULER_KEY, now()->toIso8601String()))
    ->everyMinute()
    ->name('scheduler-heartbeat');

// Nightly dump of the PostgreSQL database. Slot 02:45 beside the other Dot
// apps' backups (02:15 to 02:55). Fails loudly if pg_dump is missing.
Schedule::command(BackupPostgresDatabase::class)->dailyAt('02:45')->onOneServer();
