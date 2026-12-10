<?php

namespace App\Console\Commands;

use App\Models\AutomationApproval;
use App\Models\Milestone;
use App\Models\Project;
use App\Models\ProjectTask;
use App\Models\Team;
use App\Models\User;
use Carbon\CarbonInterface;
use Dot\Connect\Hub\Hub;
use Dot\Connect\Support\Connect;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * Business workspace, W4: tells InfoDot, for each company linked to it, what in Dot.Projects is waiting on someone: tasks overdue or due
 * today, milestones overdue or due today, and automation approvals nobody has answered.
 *
 * A project can be private to its members, so every item goes to one person only, never to the whole company: a task to its assignee (or
 * the project's owner when nobody is assigned), a milestone to the project's owner, an approval to the person asked. Someone who has not
 * signed in through InfoDot cannot be named there, so their items are left out. Archived projects are left out.
 *
 * Each report is the company's whole current set ("complete"): work done drops out on the next run, and a company with nothing waiting
 * still reports, which tells InfoDot that Dot.Projects is alive. Projects are read per company inside the explicit team-scope bypass and
 * filtered by team_id. Nothing runs while Dot Connect is off.
 */
class ReportActivityToInfoDot extends Command
{
    protected $signature = 'projects:report-activity';

    protected $description = 'Send each linked company\'s waiting project work to its InfoDot workspace.';

    /** InfoDot takes at most this many items in one report. */
    private const LIMIT = 100;

    public function handle(Hub $hub): int
    {
        if (! Connect::enabled()) {
            $this->info('Dot Connect is off; nothing sent.');

            return self::SUCCESS;
        }

        $sent = 0;
        $failed = 0;

        Team::query()->where('personal_team', false)->whereNotNull('infodot_team_uuid')->orderBy('id')
            ->each(function (Team $team) use ($hub, &$sent, &$failed) {
                $items = Project::withoutTeamScope(fn () => $this->items($team));

                try {
                    $response = $hub->request()->post('/activity', ['company' => $team->infodot_team_uuid, 'items' => $items, 'complete' => true]);
                } catch (\Throwable) {
                    $failed++;

                    return;
                }

                // 404: the company no longer holds Dot.Projects on InfoDot, or does not exist there. Nothing to tell it.
                $response->successful() || $response->status() === 404 ? $sent++ : $failed++;
            });

        $this->info("Reported for {$sent} companies, {$failed} not reached.");

        return self::SUCCESS;
    }

    /** @return list<array<string, string>> */
    private function items(Team $team): array
    {
        $today = Carbon::today();
        $items = [];
        $live = fn ($project) => $project->where('team_id', $team->id)->whereNull('archived_at');

        $tasks = ProjectTask::query()->whereHas('project', $live)->where('status', '!=', 'done')
            ->whereNotNull('due_date')->whereDate('due_date', '<=', $today)
            ->with(['project:id,team_id,name,owner_id', 'project.owner:id,infodot_user_uuid', 'assignee:id,infodot_user_uuid'])
            ->orderBy('due_date')->orderBy('id')->limit(self::LIMIT)->get();

        foreach ($tasks as $task) {
            $overdue = $task->due_date->lt($today);
            $items[] = $this->item('task-'.$task->id, $task->title.' in '.$task->project->name, $this->when($overdue, $task->due_date),
                route('projects.tasks.show', [$task->project, $task]), $overdue ? $task->due_date->copy()->addDay() : $today,
                $overdue ? 'high' : 'normal', $task->assignee ?? $task->project->owner);
        }

        $milestones = Milestone::query()->whereHas('project', $live)->where('status', '!=', 'completed')
            ->whereNotNull('due_date')->whereDate('due_date', '<=', $today)
            ->with(['project:id,team_id,name,owner_id', 'project.owner:id,infodot_user_uuid'])
            ->orderBy('due_date')->orderBy('id')->limit(self::LIMIT)->get();

        foreach ($milestones as $milestone) {
            $overdue = $milestone->due_date->lt($today);
            $items[] = $this->item('milestone-'.$milestone->id, 'Milestone '.$milestone->title.' in '.$milestone->project->name,
                $this->when($overdue, $milestone->due_date), route('projects.show', $milestone->project),
                $overdue ? $milestone->due_date->copy()->addDay() : $today, $overdue ? 'high' : 'normal', $milestone->project->owner);
        }

        $approvals = AutomationApproval::query()->where('status', 'pending')->where('expires_at', '>', now())
            ->whereHas('run', fn ($run) => $run->where('team_id', $team->id))
            ->with(['run.rule:id,name', 'user:id,infodot_user_uuid'])->oldest('id')->limit(self::LIMIT)->get();

        foreach ($approvals as $approval) {
            $items[] = $this->item('approval-'.$approval->id, 'Approve the step in '.($approval->run->rule->name ?? 'an automation'),
                'Waiting for your answer until '.$approval->expires_at->format('j M H:i'), route('automations.index'), $approval->created_at, 'high', $approval->user);
        }

        return array_slice(array_values(array_filter($items)), 0, self::LIMIT);
    }

    private function when(bool $overdue, CarbonInterface $due): string
    {
        return $overdue ? 'Overdue since '.$due->format('j M') : 'Due today';
    }

    /** @return array<string, string>|null null when the person has not signed in through InfoDot, so cannot be named there */
    private function item(string $id, string $title, string $what, string $url, CarbonInterface $at, string $priority, ?User $person): ?array
    {
        $uuid = $person?->infodot_user_uuid;

        if (! is_string($uuid) || $uuid === '') {
            return null;
        }

        return [
            'id' => $id, 'title' => mb_substr($title, 0, 160), 'what' => $what, 'url' => $url,
            'at' => ($at->isFuture() ? now() : $at)->toIso8601String(), 'priority' => $priority, 'audience' => 'person', 'person' => $uuid,
        ];
    }
}
