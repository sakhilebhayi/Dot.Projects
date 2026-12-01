<?php

namespace Tests\Feature;

use App\Events\ProjectClosed;
use App\Livewire\Projects\ProjectBoard;
use App\Models\Milestone;
use App\Models\Project;
use App\Models\ProjectTask;
use App\Models\User;
use App\Services\AiProjectPlannerService;
use App\Services\ProjectWork;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

/** EA-4: closure from every path, atomic closure, board drops and the AI planner (F-01..F-04). */
class FunctionalCorrectnessTest extends TestCase
{
    use RefreshDatabase;

    /** @return array{owner: User, project: Project, task: ProjectTask} */
    private function oneTaskLeft(): array
    {
        $owner = User::factory()->withPersonalTeam()->create();
        $this->actingAs($owner);
        $project = Project::create(['team_id' => $owner->currentTeam->id, 'owner_id' => $owner->id, 'name' => 'Kiln', 'status' => 'active']);
        $m = Milestone::create(['project_id' => $project->id, 'title' => 'Done soon']);
        $project->tasks()->create(['title' => 'Finished', 'status' => 'done', 'milestone_id' => $m->id]);
        $task = $project->tasks()->create(['title' => 'Last one', 'status' => 'in_progress', 'milestone_id' => $m->id]);

        return ['owner' => $owner, 'project' => $project, 'task' => $task];
    }

    public function test_finishing_the_last_task_outside_the_board_proposes_closure(): void
    {
        ['owner' => $owner, 'project' => $project, 'task' => $task] = $this->oneTaskLeft();

        app(ProjectWork::class)->updateTask($task, ['status' => 'done'], $owner);

        $this->assertSame('pending_closure_approval', $project->fresh()->status);
    }

    public function test_closing_twice_closes_once(): void
    {
        Event::fake([ProjectClosed::class]);
        ['project' => $project, 'task' => $task] = $this->oneTaskLeft();
        $task->forceFill(['status' => 'done'])->save();
        $project->milestones()->update(['status' => 'completed']);
        $project->forceFill(['status' => 'pending_closure_approval'])->save();
        $a = Project::query()->find($project->id);
        $b = Project::query()->find($project->id);

        $this->assertTrue($a->confirmClosure());
        $this->assertFalse($b->confirmClosure(), 'the second request saw a stale status and must not close again');
        Event::assertDispatchedTimes(ProjectClosed::class, 1);
    }

    public function test_a_drop_without_a_card_is_refused_not_a_500(): void
    {
        ['project' => $project] = $this->oneTaskLeft();

        Livewire::test(ProjectBoard::class, ['project' => $project])->call('moveTask', '', 'done')->assertStatus(422);
    }

    public function test_the_ai_planner_signs_with_an_api_key_and_keeps_only_a_valid_plan(): void
    {
        config(['services.anthropic.api_key' => 'test-key', 'services.anthropic.model' => 'claude-sonnet-5-5']);
        ['project' => $project, 'owner' => $owner] = $this->oneTaskLeft();
        $plan = json_encode(['milestones' => [
            ['title' => str_repeat('M', 400), 'tasks' => [['title' => 'Real task', 'priority' => 'high'], ['priority' => 'low'], 'junk']],
            ['description' => 'no title'],
        ]]);
        Http::fake(['api.anthropic.com/*' => Http::response(['content' => [['text' => $plan]], 'usage' => ['output_tokens' => 10]])]);

        $out = (new AiProjectPlannerService)->generatePlan($project, $owner->id);

        Http::assertSent(fn (Request $r) => $r->hasHeader('x-api-key', 'test-key') && $r->hasHeader('anthropic-version') && ! $r->hasHeader('Authorization'));
        $this->assertCount(1, $out['milestones']);
        $this->assertSame(255, mb_strlen($out['milestones'][0]['title']));
        $this->assertSame(['Real task'], array_column($out['milestones'][0]['tasks'], 'title'));
    }

    public function test_an_unreachable_ai_answers_no_plan_instead_of_failing(): void
    {
        config(['services.anthropic.api_key' => 'test-key']);
        ['project' => $project, 'owner' => $owner] = $this->oneTaskLeft();
        Http::fake(fn () => throw new ConnectionException('timed out'));

        $this->assertNull((new AiProjectPlannerService)->generatePlan($project, $owner->id));
    }
}
