<?php

// Owner order 2026-11-27: until the whole Dot ecosystem is built, the shared host runs only scheduled work that
// sends email and notifications (plus queue workers that deliver queued mail and the heartbeats the watchdogs
// read). Everything else, nightly backups included, is paused. Restart: DOT_CRON_ESSENTIAL_ONLY=false, then
// `php artisan config:cache`. See App\Support\EssentialCron and `php artisan dot:cron-status`.
return [
    'essential_only' => (bool) env('DOT_CRON_ESSENTIAL_ONLY', true),

    // Kept on every platform: queue workers deliver queued email and notifications; heartbeats keep the
    // scheduler watchdogs quiet.
    'always' => [
        'queue:work',
        'heartbeat',
    ],

    // This platform's scheduled jobs that send email or notifications (matched against the command or name).
    'essential' => [
        // The integrations outbox: every in-app notice (assignments, approvals, escalations, reminders, timesheets) is
        // emailed through Dot.Notify from here, once the Notify secrets are set on this host (EA-2, I-01).
        'integrations:deliver',
        // Daily reminders of milestones due in the next two days.
        'projects:check-milestones-due',
        // Dated automation rules notify and escalate, waiting runs resume and unanswered approvals expire (EA-2, I-02).
        'automations:sweep',
        // Business workspace W4: feeds the company's activity and notifications centre on InfoDot (owner decision 2026-12-10, as for
        // Dot.Tasks and Dot.HR). Remove this line to pause it with the other jobs.
        'projects:report-activity',
    ],
];
