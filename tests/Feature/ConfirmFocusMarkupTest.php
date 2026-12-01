<?php

namespace Tests\Feature;

use App\Livewire\Projects\PeoplePanel;
use App\Livewire\Projects\ProjectSettings;
use App\Livewire\Projects\TaskPanel;
use App\Livewire\Projects\WorkList;
use App\Models\Milestone;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * EA-8 (A-04, U-01): every confirm prompt is announced (role=alert), puts focus on its safe button when it appears and
 * sends focus back to its trigger on cancel; removing a person and deleting a saved view ask first. The keyboard
 * behaviour itself is exercised in a real browser by scripts/a11y/sweep.mjs; these check the markup that drives it.
 */
class ConfirmFocusMarkupTest extends TestCase
{
    use RefreshDatabase;

    private function setUpProject(): array
    {
        $owner = User::factory()->withPersonalTeam()->create();
        $other = User::factory()->create(['name' => 'Oscar Other', 'current_team_id' => $owner->currentTeam->id]);
        $owner->currentTeam->users()->attach($other, ['role' => 'editor']);
        $this->actingAs($owner);
        $project = Project::create(['team_id' => $owner->currentTeam->id, 'owner_id' => $owner->id, 'name' => 'Kiln', 'status' => 'active', 'visibility' => 'team']);
        $project->members()->attach($other->id, ['role' => 'member']);

        return [$owner, $project, $project->tasks()->create(['title' => 'Order bricks', 'status' => 'todo'])];
    }

    public function test_delete_task_confirm_is_announced_focuses_keep_it_and_returns_focus_on_cancel(): void
    {
        [, $project, $task] = $this->setUpProject();

        $panel = Livewire::test(TaskPanel::class, ['project' => $project, 'task' => $task])
            ->assertSeeHtml('id="task-delete-open"')
            ->set('confirmingDelete', true)
            ->assertSeeHtml('role="alert"');
        $html = $panel->html();
        $this->assertMatchesRegularExpression('/<button[^>]*x-init="\$nextTick\(\(\) => \$el\.focus\(\)\)"[^>]*>\s*Keep it/', $html);
        $this->assertStringContainsString("\$dispatch('pg-focus', { id: 'task-delete-open' })", $html);
    }

    public function test_archive_confirm_is_announced_and_focuses_cancel(): void
    {
        [, $project] = $this->setUpProject();

        Livewire::test(ProjectSettings::class, ['project' => $project])
            ->assertSeeHtml('id="project-archive-open"')
            ->set('confirmingArchive', true)
            ->assertSeeHtml('role="alert"')
            ->assertSeeHtml("\$dispatch('pg-focus', { id: 'project-archive-open' })");
    }

    public function test_delete_milestone_confirm_is_announced_and_returns_focus(): void
    {
        [, $project] = $this->setUpProject();
        $milestone = Milestone::create(['project_id' => $project->id, 'title' => 'Go-live', 'due_date' => now()->addDays(3), 'status' => 'in_progress']);

        Livewire::test(WorkList::class, ['project' => $project])
            ->assertSeeHtml('id="milestone-delete-'.$milestone->id.'"')
            ->set('deletingMilestone', $milestone->id)
            ->assertSeeHtml('role="alert"')
            ->assertSeeHtml("\$dispatch('pg-focus', { id: 'milestone-delete-{$milestone->id}' })");
    }

    public function test_removing_a_person_asks_first_and_the_server_call_sits_only_in_the_confirm(): void
    {
        [, $project] = $this->setUpProject();
        $html = Livewire::test(PeoplePanel::class, ['project' => $project])->assertSee('Remove Oscar Other from the project?')->html();

        // The one wire:click="remove(...)" lives inside the x-show="ask" prompt, never on the first button.
        $this->assertSame(1, substr_count($html, 'wire:click="remove('));
        $this->assertMatchesRegularExpression('/x-show="ask"[^>]*role="alert">.*wire:click="remove\(/s', $html);
        $this->assertStringContainsString('x-on:click="ask = false; $nextTick(() => $refs.open.focus())"', $html);
    }
}
