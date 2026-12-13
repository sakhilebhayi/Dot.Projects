<?php

namespace Tests\Feature;

use App\Livewire\Projects\CreateProject;
use App\Livewire\Templates\Library;
use App\Models\Project;
use App\Models\User;
use App\Services\ProjectTemplates;
use App\Services\TemplateChoices;
use App\Services\TemplateUses;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Connected template library T5 in Projects: find a template by name, purpose or industry, and come back to the ones
 * you started from. The choice already made never disappears from under the person.
 */
class TemplateDiscoveryTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-07 09:00:00');
        $this->owner = User::factory()->withPersonalTeam()->create();
        $this->actingAs($this->owner);
    }

    private function make(string $source, string $name): void
    {
        Livewire::test(CreateProject::class)->set('source', $source)->set('name', $name)->call('save')->assertHasNoErrors();
    }

    public function test_search_matches_every_word_in_the_name_purpose_or_industry(): void
    {
        $this->assertTrue(ProjectTemplates::matches(['Planned maintenance shutdown', 'A plant shut down', 'Mining and natural resources'], ''));
        $this->assertTrue(ProjectTemplates::matches(['Planned maintenance shutdown', null, 'Mining and natural resources'], '  MINING   shutdown '));
        $this->assertFalse(ProjectTemplates::matches(['Planned maintenance shutdown', null, 'Mining'], 'shutdown sprint'));

        $choices = app(TemplateChoices::class)->for($this->owner->currentTeam, $this->owner, 'mining');
        $this->assertSame(['mining'], $choices['starters']->keys()->all());
        $this->assertSame(2, $choices['matching']);
    }

    public function test_the_new_project_screen_narrows_the_list_and_keeps_the_choice_already_made(): void
    {
        Livewire::test(CreateProject::class)
            ->set('find', 'sprints')
            ->assertSee('1 template matches.')
            ->assertSee('Software release in sprints')
            ->assertDontSee('Planned maintenance shutdown')
            ->set('source', 'starter:shutdown')
            ->set('find', 'sprints')
            ->assertSee('Planned maintenance shutdown')
            ->assertSet('source', 'starter:shutdown')
            ->set('find', 'zzz')
            ->assertSee('No template matches “zzz”')
            ->assertSee('Planned maintenance shutdown');

        Livewire::withQueryParams(['template' => 'starter:shutdown'])->test(CreateProject::class)
            ->set('find', 'client')->assertSee('Planned maintenance shutdown')->assertSee('Client engagement');
    }

    public function test_starting_from_a_template_puts_it_under_recently_used_once(): void
    {
        $this->make('starter:shutdown', 'Plant 2 shutdown');
        Carbon::setTestNow('2026-12-07 09:05:00');
        $this->make('starter:marketing-campaign', 'Spring campaign');
        Carbon::setTestNow('2026-12-07 09:10:00');
        $this->make('starter:shutdown', 'Plant 3 shutdown');
        Livewire::test(CreateProject::class)->set('name', 'Blank')->call('save');

        $recent = app(TemplateUses::class)->recent($this->owner, $this->owner->currentTeam);
        $this->assertSame(['starter:shutdown', 'starter:marketing-campaign'], array_column($recent, 'ref'));
        $this->assertSame(2, DB::table('project_template_uses')->count());

        $html = Livewire::test(CreateProject::class)->assertSee('Recently used')->assertSee('None yet.')->assertDontSee('Only the ones under Recently used')->html();
        $this->assertSame(1, substr_count($html, 'value="starter:shutdown"'), 'one option, never two with the same value');
        $this->assertLessThan(strpos($html, 'Mining and natural resources') ?: PHP_INT_MAX, strpos($html, 'Recently used'));

        Livewire::test(CreateProject::class)->set('find', 'shutdown')->assertDontSee('Recently used');

        $this->get(route('templates.index'))->assertOk()->assertSee('Recently used')
            ->assertSee(route('projects.create', ['template' => 'starter:shutdown']), false);
    }

    public function test_recently_used_is_per_person_and_business_and_drops_a_removed_template(): void
    {
        $team = $this->owner->currentTeam;
        $source = Project::create(['team_id' => $team->id, 'owner_id' => $this->owner->id, 'name' => 'S', 'status' => 'active']);
        $ours = app(ProjectTemplates::class)->capture($source, $this->owner, 'Our way', null);
        $this->make('team:'.$ours->id, 'From ours');
        Livewire::test(CreateProject::class)->assertSee('Only the ones under Recently used')->assertDontSee('None yet.');
        $this->assertSame(['team:'.$ours->id], array_column(app(TemplateUses::class)->recent($this->owner, $team), 'ref'));

        $colleague = User::factory()->create();
        $team->users()->attach($colleague, ['role' => 'admin']);
        $colleague->forceFill(['current_team_id' => $team->id])->save();
        $this->assertSame([], app(TemplateUses::class)->recent($colleague, $team));

        Livewire::test(Library::class)->call('remove', $ours->id);
        $this->assertSame([], app(TemplateUses::class)->recent($this->owner, $team));

        app(TemplateUses::class)->record($this->owner, $team, 'starter:nope');
        $this->assertSame(1, DB::table('project_template_uses')->count(), 'an unknown template is never recorded');
    }

    public function test_a_project_infodot_makes_on_someones_behalf_is_not_their_recent_choice(): void
    {
        app(ProjectTemplates::class)->create($this->owner->currentTeam, $this->owner, 'starter:shutdown', ['name' => 'From a step', 'start' => Carbon::today()]);
        $this->assertSame(0, DB::table('project_template_uses')->count());
    }

    public function test_the_templates_page_searches_both_lists(): void
    {
        Livewire::test(Library::class)
            ->set('find', 'client')
            ->assertSee('Client engagement')
            ->assertDontSee('Planned maintenance shutdown')
            ->set('find', 'zzz')
            ->assertSee('No template matches “zzz”')
            ->assertDontSee('Starters');
    }
}
