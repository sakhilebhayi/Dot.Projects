<?php

namespace Tests\Feature;

use App\Livewire\Projects\ProjectBoard;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/** EA-6 (X-01): every card can be moved without dragging, by keyboard or touch. */
class BoardKeyboardMoveTest extends TestCase
{
    use RefreshDatabase;

    public function test_editors_get_a_labelled_move_control_and_viewers_do_not(): void
    {
        $owner = User::factory()->withPersonalTeam()->create();
        $viewer = User::factory()->create(['current_team_id' => $owner->currentTeam->id]);
        $owner->currentTeam->users()->attach($viewer, ['role' => 'viewer']);
        $this->actingAs($owner);
        $project = Project::create(['team_id' => $owner->currentTeam->id, 'owner_id' => $owner->id, 'name' => 'Kiln', 'status' => 'active']);
        $task = $project->tasks()->create(['title' => 'Order bricks', 'status' => 'todo']);

        Livewire::test(ProjectBoard::class, ['project' => $project])
            ->assertSeeHtml('id="move-'.$task->id.'"')->assertSee('Move Order bricks to')->assertSee('Move to Done')
            ->call('moveTask', (string) $task->id, 'done');
        $this->assertSame('done', $task->fresh()->status);

        Livewire::actingAs($viewer)->test(ProjectBoard::class, ['project' => $project])->assertDontSeeHtml('id="move-'.$task->id.'"');
    }

    /** EA-8 (A-01): a move is said aloud in a status region and focus is sent back to the moved card's select. */
    public function test_a_move_is_announced_and_focus_is_returned_to_the_cards_select(): void
    {
        $owner = User::factory()->withPersonalTeam()->create();
        $this->actingAs($owner);
        $project = Project::create(['team_id' => $owner->currentTeam->id, 'owner_id' => $owner->id, 'name' => 'Kiln', 'status' => 'active']);
        $task = $project->tasks()->create(['title' => 'Order bricks', 'status' => 'todo']);

        Livewire::test(ProjectBoard::class, ['project' => $project])
            ->assertSeeHtml('role="status"')
            ->call('moveTask', $task->id, 'done')
            ->assertSet('announcement', 'Moved Order bricks to Done')
            ->assertSee('Moved Order bricks to Done')
            ->assertDispatched('pg-focus', id: 'move-'.$task->id);
    }
}
