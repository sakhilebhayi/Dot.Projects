<?php

namespace App\Services;

use App\Models\Project;
use App\Models\Team;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * What happens to a person's place in a business's projects when they leave the business (EA-2, E-03).
 *
 * Called whenever someone stops being a member: removed by an admin, leaving, or no longer listed by InfoDot.
 * Their project memberships in that business go, so they stop receiving its reminders and notices, and projects
 * they owned there pass to the business owner (logged). Their recorded work (time, comments, decisions) stays.
 */
final class MembershipCleanup
{
    public static function left(Team $team, User $person): void
    {
        if ((int) $team->user_id === (int) $person->id) {
            return; // an owner cannot leave their own business
        }

        DB::transaction(function () use ($team, $person) {
            Activity::recordTeam('team.member_removed', $team, ['user_id' => $person->id]);
            Project::withoutTeamScope(function () use ($team, $person) {
                $ids = Project::query()->where('team_id', $team->id)->pluck('id');
                DB::table('project_members')->whereIn('project_id', $ids)->where('user_id', $person->id)->delete();
                // Open work they held goes back to unassigned; finished work keeps its record (EA-8, N-01).
                DB::table('project_tasks')->whereIn('project_id', $ids)->where('assignee_id', $person->id)->where('status', '!=', 'done')->update(['assignee_id' => null]);

                Project::query()->where('team_id', $team->id)->where('owner_id', $person->id)->get()
                    ->each(function (Project $project) use ($team, $person) {
                        $project->forceFill(['owner_id' => $team->user_id])->save();
                        Activity::record('project.owner_handed_over', $project, ['owner_id' => ['from' => $person->id, 'to' => (int) $team->user_id], 'reason' => 'left_business']);
                    });
            });
        });
    }
}
