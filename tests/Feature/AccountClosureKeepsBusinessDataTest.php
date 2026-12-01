<?php

namespace Tests\Feature;

use App\Models\IntegrationDelivery;
use App\Models\Project;
use App\Models\TimeEntry;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Jetstream\Http\Livewire\DeleteUserForm;
use Livewire\Livewire;
use Tests\TestCase;

/** EA-1 (D-01): closing an account never deletes another business's projects, time or comments. */
class AccountClosureKeepsBusinessDataTest extends TestCase
{
    use RefreshDatabase;

    /** @return array{owner: User, editor: User, project: Project} */
    private function business(): array
    {
        $owner = User::factory()->withPersonalTeam()->create(['name' => 'Thandi Owner']);
        $editor = User::factory()->withPersonalTeam()->create(['name' => 'Sipho Editor']);
        $team = $owner->currentTeam;
        $team->users()->attach($editor, ['role' => 'editor']);
        $project = Project::withoutTeamScope(fn () => Project::create(['team_id' => $team->id, 'owner_id' => $editor->id, 'name' => 'Kiln reline', 'status' => 'active']));

        return ['owner' => $owner, 'editor' => $editor, 'project' => $project];
    }

    private function close(User $user): void
    {
        $this->actingAs($user);
        Livewire::test(DeleteUserForm::class)->set('password', 'password')->call('deleteUser')->assertHasNoErrors();
    }

    public function test_projects_owned_in_another_business_pass_to_its_owner(): void
    {
        ['owner' => $owner, 'editor' => $editor, 'project' => $project] = $this->business();
        $ownTeamId = $editor->currentTeam->id;
        $mine = Project::withoutTeamScope(fn () => Project::create(['team_id' => $ownTeamId, 'owner_id' => $editor->id, 'name' => 'My own', 'status' => 'active']));

        $this->close($editor);

        $kept = Project::withoutTeamScope(fn () => Project::query()->find($project->id));
        $this->assertNotNull($kept, 'the business lost its project');
        $this->assertSame($owner->id, (int) $kept->owner_id);
        $this->assertNull(Project::withoutTeamScope(fn () => Project::query()->find($mine->id)), 'the person\'s own business goes with them');
        // The hand-over is in that business's audit trail, so the account stays as an anonymous author (EA-3).
        $this->assertSame('Former member', $editor->fresh()->name);
        $this->assertDatabaseHas('activities', ['project_id' => $project->id, 'action' => 'project.owner_handed_over']);
    }

    public function test_time_and_comments_left_behind_keep_the_account_as_an_anonymous_record(): void
    {
        ['owner' => $owner, 'editor' => $editor, 'project' => $project] = $this->business();
        $entry = new TimeEntry(['project_id' => $project->id, 'work_date' => '2026-11-30', 'minutes' => 90]);
        $entry->forceFill(['team_id' => $project->team_id, 'user_id' => $editor->id])->save();
        $project->comments()->create(['user_id' => $editor->id, 'body' => 'Bricks arrive Tuesday']);
        $email = $editor->email;
        IntegrationDelivery::query()->forceCreate(['integration' => 'notify', 'team_id' => $project->team_id, 'event' => 'task_assigned', 'key' => 'task_assigned:1:'.sha1($email), 'payload' => ['a' => 1], 'status' => 'pending', 'attempts' => 0, 'next_attempt_at' => now()]);

        $this->close($editor);

        $left = User::query()->find($editor->id);
        $this->assertNotNull($left, 'the record stays so the work keeps its author and cost');
        $this->assertSame('Former member', $left->name);
        $this->assertStringEndsWith('@accounts.invalid', $left->email);
        $this->assertNull($left->infodot_user_uuid);
        $this->assertSame(0, $left->teams()->count());
        $this->assertSame(90, (int) TimeEntry::query()->withoutGlobalScopes()->whereKey($entry->id)->value('minutes'));
        $this->assertDatabaseHas('project_comments', ['user_id' => $editor->id, 'body' => 'Bricks arrive Tuesday']);
        $this->assertDatabaseMissing('integration_deliveries', ['key' => 'task_assigned:1:'.sha1($email)]);
        $this->assertGuest();
        $this->post('/login', ['email' => $email, 'password' => 'password']);
        $this->assertGuest();
    }

    public function test_an_account_that_left_nothing_in_other_businesses_is_deleted_outright(): void
    {
        $loner = User::factory()->withPersonalTeam()->create();
        $this->close($loner);
        $this->assertNull($loner->fresh());
    }

    public function test_the_database_refuses_a_raw_delete_that_would_take_business_records(): void
    {
        ['editor' => $editor] = $this->business();

        $this->expectException(QueryException::class);
        $editor->delete();
    }
}
