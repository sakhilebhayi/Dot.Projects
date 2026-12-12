<?php

namespace App\Services\InfoDot;

use App\Models\Concerns\TeamScopeBypass;
use App\Models\Project;
use App\Models\ProjectRisk;
use App\Models\ProjectTask;
use App\Models\Team;
use App\Models\User;
use Dot\Connect\Contracts\SummaryProvider;
use Dot\Connect\Jwt\Pass;
use Illuminate\Database\Eloquent\Builder;

/**
 * GET /api/connect/v1/summary in Dot.Projects (R-81): counts of the projects a person can see in a business, so Dot.Brains
 * can say "two projects are past their due date" without reading one. Totals only: no name, no date, no person. A private
 * project counts only for its members, its owner and the business owner, as on the screen. Only for a person in the
 * business; a platform acting as itself gets nothing.
 */
class ProjectsSummary implements SummaryProvider
{
    public function summary(string $companyUuid, Pass $pass): ?array
    {
        if (! $pass->isForPerson() || $pass->companyUuid !== $companyUuid) {
            return null;
        }

        $team = Team::where('infodot_team_uuid', $companyUuid)->first();
        $person = User::where('infodot_user_uuid', $pass->personUuid)->first();

        if ($team === null || $person === null || ! $person->belongsToTeam($team)) {
            return null;
        }

        return TeamScopeBypass::run(function () use ($team, $person): array {
            $today = now()->toDateString();
            $seen = fn (): Builder => Project::query()->where('projects.team_id', $team->id)->whereNull('projects.archived_at')
                ->where(fn (Builder $q) => $q->where('projects.visibility', 'team')->orWhere('projects.owner_id', $person->id)
                    ->orWhereRaw('? = ?', [$team->user_id, $person->id])
                    ->orWhereExists(fn ($m) => $m->selectRaw('1')->from('project_members')->whereColumn('project_members.project_id', 'projects.id')->where('project_members.user_id', $person->id)));
            $open = fn (): Builder => $seen()->where('projects.status', '!=', 'completed');
            $openIds = $open()->pluck('projects.id');
            $tasks = fn (): Builder => ProjectTask::query()->whereIn('project_tasks.project_id', $openIds)->where('project_tasks.status', '!=', 'done');

            return [
                'projects_open' => $openIds->count(),
                'projects_past_due' => $open()->whereNotNull('projects.due_date')->whereDate('projects.due_date', '<', $today)->count(),
                'projects_on_hold' => $open()->where('projects.status', 'on_hold')->count(),
                'projects_waiting_for_closure_approval' => $open()->where('projects.status', 'pending_closure_approval')->count(),
                'projects_completed_in_the_last_90_days' => $seen()->where('projects.status', 'completed')->where('projects.closure_reviewed_at', '>=', now()->subDays(90))->count(),
                'open_tasks_in_open_projects' => $tasks()->count(),
                'overdue_tasks_in_open_projects' => $tasks()->whereNotNull('project_tasks.due_date')->whereDate('project_tasks.due_date', '<', $today)->count(),
                'live_risks_in_open_projects' => ProjectRisk::query()->whereIn('project_id', $openIds)->whereIn('status', ProjectRisk::LIVE)->count(),
            ];
        });
    }
}
