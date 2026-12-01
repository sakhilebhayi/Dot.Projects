<?php

namespace Tests\Feature;

use App\Actions\Jetstream\RemoveTeamMember;
use App\Livewire\Security\DataPage;
use App\Models\Activity as ActivityLine;
use App\Models\AutomationRule;
use App\Models\Project;
use App\Models\User;
use App\Services\Activity;
use App\Services\Automations;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Jetstream\Contracts\AddsTeamMembers;
use Livewire\Livewire;
use LogicException;
use Tests\TestCase;

/** EA-3: the business-level audit trail (A-01) and its integrity (A-02). */
class AuditTrailTest extends TestCase
{
    use RefreshDatabase;

    public function test_membership_changes_are_recorded_and_shown_to_the_owner(): void
    {
        $boss = User::factory()->withPersonalTeam()->create(['name' => 'Bongi Boss']);
        $team = $boss->currentTeam;
        $ed = User::factory()->create(['name' => 'Ed Editor']);
        $this->actingAs($boss);

        app(AddsTeamMembers::class)->add($boss, $team, $ed->email, 'editor');
        app(RemoveTeamMember::class)->remove($boss, $team, $ed);

        $actions = ActivityLine::query()->withoutGlobalScopes()->where('team_id', $team->id)->whereNull('project_id')->orderBy('id')->pluck('action')->all();
        $this->assertSame(['team.member_added', 'team.member_removed'], $actions);
        Livewire::test(DataPage::class)->assertSee('Business audit trail')->assertSee('added Ed Editor to the business as editor')->assertSee('took Ed Editor out of the business');
    }

    public function test_rule_changes_are_recorded_by_the_person_not_as_the_rule(): void
    {
        $boss = User::factory()->withPersonalTeam()->create(['name' => 'Bongi Boss']);
        $team = $boss->currentTeam;
        $this->actingAs($boss);
        $rule = AutomationRule::query()->forceCreate(['team_id' => $team->id, 'name' => 'Nudge', 'trigger' => 'task.created', 'params' => [], 'conditions' => [], 'actions' => [], 'created_by' => $boss->id]);

        app(Automations::class)->setActive($rule, $boss, true);

        $line = ActivityLine::query()->withoutGlobalScopes()->where('action', 'automation_rule.switched_on')->sole();
        $this->assertSame($boss->id, (int) $line->user_id);
        Livewire::test(DataPage::class)->assertSee('switched on the rule “Nudge”');
    }

    public function test_lines_cannot_be_changed_or_deleted_and_outlive_their_project(): void
    {
        $boss = User::factory()->withPersonalTeam()->create();
        $this->actingAs($boss);
        $project = Project::create(['team_id' => $boss->currentTeam->id, 'owner_id' => $boss->id, 'name' => 'Kiln', 'status' => 'active']);
        $line = Activity::record('project.created', $project);

        try {
            $line->forceFill(['action' => 'nothing.happened'])->save();
            $this->fail('An activity line was changed.');
        } catch (LogicException) {
        }
        try {
            $line->delete();
            $this->fail('An activity line was deleted.');
        } catch (LogicException) {
        }

        $project->delete();
        $kept = ActivityLine::query()->withoutGlobalScopes()->find($line->id);
        $this->assertNotNull($kept, 'deleting a project keeps its history with the business');
        $this->assertNull($kept->project_id);
    }

    public function test_the_page_says_when_retention_is_paused(): void
    {
        $boss = User::factory()->withPersonalTeam()->create();
        $this->actingAs($boss);
        config(['dot_cron.essential_only' => true]);
        Livewire::test(DataPage::class)->assertSee('paused on this server');
        config(['dot_cron.essential_only' => false]);
        Livewire::test(DataPage::class)->assertDontSee('paused on this server');
    }
}
