<?php

namespace App\Console\Commands;

use App\Models\Milestone;
use App\Models\Project;
use App\Models\User;
use App\Notifications\MilestoneDueSoonNotification;
use Illuminate\Console\Command;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Carbon;

/**
 * Notifies a project's owner and members when one of its milestones is due
 * within the next two days and hasn't been completed yet. Intended to run
 * daily (see routes/console.php). Sends one reminder per milestone per
 * person per calendar day (the notice carries its reminder date), so re-running
 * the command (or a missed schedule catching up) doesn't spam the same
 * reminder every run.
 */
class CheckMilestonesDueSoon extends Command
{
    protected $signature = 'projects:check-milestones-due';

    protected $description = 'Notify project owners and members about milestones due within the next two days.';

    public function handle(): int
    {
        // Runs from the scheduler with nobody signed in and covers every team, so it switches
        // the (fail-closed) project team scope off explicitly.
        return Project::withoutTeamScope(fn (): int => $this->remind());
    }

    private function remind(): int
    {
        $windowEnd = Carbon::today()->addDays(2)->toDateString();
        $windowStart = Carbon::today()->toDateString();

        $milestones = Milestone::query()
            ->whereNotNull('due_date')
            ->whereDate('due_date', '<=', $windowEnd)
            ->whereDate('due_date', '>=', $windowStart)
            ->where('status', '!=', 'completed')
            // Archived and finished projects send no reminders (EA-2, E-03).
            ->whereHas('project', fn ($q) => $q->whereNull('archived_at')->whereNotIn('status', ['completed', 'closed']))
            ->with(['project.owner', 'project.members', 'project.team'])
            ->get();

        $today = Carbon::today()->toDateString();
        $notified = 0;

        // One reminder per milestone per person per day, found with one query for the whole run (EA-8, N-02).
        // Filtered in PHP rather than a `data->milestone_id` JSON-path query so this works identically
        // regardless of the notifications.data column's declared type across database drivers.
        $sent = [];
        $personIds = $milestones->flatMap(fn ($m) => collect([$m->project->owner])->merge($m->project->members)->filter()->pluck('id'))->unique()->all();
        if ($personIds !== []) {
            DatabaseNotification::query()
                ->where('type', MilestoneDueSoonNotification::class)
                ->where('notifiable_type', (new User)->getMorphClass())
                ->whereIn('notifiable_id', $personIds)
                ->where('created_at', '>=', Carbon::today()->subDay())
                ->get(['notifiable_id', 'data'])
                ->each(function ($n) use (&$sent, $today) {
                    if (($n->data['reminder_date'] ?? null) === $today) {
                        $sent[$n->notifiable_id.':'.($n->data['milestone_id'] ?? '')] = true;
                    }
                });
        }

        foreach ($milestones as $milestone) {
            $project = $milestone->project; // project_id is a required foreign key

            $recipients = collect([$project->owner])
                ->merge($project->members)
                ->filter()
                ->unique('id')
                // Only people still in the business who can still see the project (EA-2, E-03).
                ->filter(fn ($u) => $u->belongsToTeam($project->team) && $project->canBeSeenBy($u));

            foreach ($recipients as $recipient) {
                $key = $recipient->id.':'.$milestone->id;
                if (isset($sent[$key])) {
                    continue;
                }

                $recipient->notify(new MilestoneDueSoonNotification($milestone, $today));
                $sent[$key] = true;
                $notified++;
            }
        }

        $this->info("Sent {$notified} milestone due-soon notification(s).");

        return self::SUCCESS;
    }
}
