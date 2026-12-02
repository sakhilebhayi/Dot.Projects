<?php

namespace Tests\Feature;

use App\Livewire\Time\MyWeek;
use App\Models\Project;
use App\Models\ProjectChange;
use App\Models\ProjectTask;
use App\Models\User;
use App\Services\ChangeControl;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * EA-8d: the fixes for what the independent re-score reproduced.
 */
class Ea8dRescoreFixesTest extends TestCase
{
    use RefreshDatabase;

    private function project(User $owner, string $status = 'active'): Project
    {
        return Project::create(['team_id' => $owner->currentTeam->id, 'owner_id' => $owner->id, 'name' => 'Rollout', 'status' => $status]);
    }

    private function task(Project $project, string $status, ?int $milestoneId = null): ProjectTask
    {
        return ProjectTask::create(['project_id' => $project->id, 'milestone_id' => $milestoneId, 'title' => 'T'.uniqid(), 'status' => $status, 'priority' => 'medium']);
    }

    public function test_a_project_with_an_open_task_outside_every_milestone_is_not_proposed_for_closure(): void
    {
        $owner = User::factory()->withPersonalTeam()->create();
        $project = $this->project($owner);
        $milestone = $project->milestones()->create(['title' => 'Phase 1', 'status' => 'pending']);
        $this->task($project, 'done', $milestone->id);
        $this->task($project, 'backlog', null);
        $milestone->fresh()->syncStatusFromTasks();

        $this->assertFalse($project->fresh()->closeIfAllMilestonesCompleted());
        $this->assertSame('active', $project->fresh()->status);
    }

    public function test_an_empty_milestone_does_not_block_closure_once_the_work_is_done(): void
    {
        $owner = User::factory()->withPersonalTeam()->create();
        $project = $this->project($owner);
        $done = $project->milestones()->create(['title' => 'Phase 1', 'status' => 'pending']);
        $project->milestones()->create(['title' => 'Someday', 'status' => 'pending']);
        $this->task($project, 'done', $done->id);
        $done->fresh()->syncStatusFromTasks();

        $this->assertTrue($project->fresh()->closeIfAllMilestonesCompleted());
        $this->assertSame('pending_closure_approval', $project->fresh()->status);
    }

    public function test_new_work_withdraws_a_closure_that_is_waiting_for_confirmation(): void
    {
        $owner = User::factory()->withPersonalTeam()->create();
        $project = $this->project($owner, 'pending_closure_approval');
        $project->milestones()->create(['title' => 'Phase 1', 'status' => 'completed']);

        $this->task($project, 'backlog', null);

        $this->assertSame('active', $project->fresh()->status);
    }

    public function test_the_time_page_only_lists_tasks_of_a_project_the_person_can_log_time_on(): void
    {
        $owner = User::factory()->withPersonalTeam()->create();
        $mine = $this->project($owner);
        $this->task($mine, 'backlog');

        $other = User::factory()->withPersonalTeam()->create();
        $foreign = $this->project($other);
        $secret = $this->task($foreign, 'backlog');

        $html = Livewire::actingAs($owner)->test(MyWeek::class)->set('project', (string) $foreign->id)->html();

        $this->assertStringNotContainsString($secret->title, $html);
    }

    public function test_only_one_of_two_overlapping_decisions_on_a_change_lands(): void
    {
        $owner = User::factory()->withPersonalTeam()->create();
        $approver = User::factory()->create();
        $owner->currentTeam->users()->attach($approver, ['role' => 'admin']);
        $project = $this->project($owner);
        $change = ProjectChange::forceCreate([
            'project_id' => $project->id, 'number' => 1, 'title' => 'Move go-live', 'reason' => 'Vendor slipped',
            'status' => 'submitted', 'requested_by' => $owner->id, 'approver_id' => $approver->id, 'submitted_at' => now(),
        ]);

        $approver->forceFill(['current_team_id' => $owner->currentTeam->id])->save();
        $this->actingAs($approver);

        $copyA = ProjectChange::query()->find($change->id);
        $copyB = ProjectChange::query()->find($change->id);
        $service = app(ChangeControl::class);

        $service->decide($copyA, $approver, false, 'Not now');
        try {
            $service->decide($copyB, $approver, true, null);
            $this->fail('The second, stale decision must be refused.');
        } catch (ValidationException) {
        }

        $this->assertSame('rejected', $change->fresh()->status);
    }
}
