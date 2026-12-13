<?php

namespace Tests\Feature;

use App\Livewire\Projects\CreateProject;
use App\Livewire\Templates\Library;
use App\Models\Team;
use App\Models\User;
use App\Services\TemplateChoices;
use App\Support\StarterTemplates;
use Dot\Connect\Exceptions\ConnectUnavailable;
use Dot\Connect\Hub\PersonContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Connected template library T5, owner decisions 13 December 2026: InfoDot sends the business's journey stage, every
 * starter is tagged Start, Manage or Grow, and the New project screen and the Templates page lead with the starters for
 * that stage that suit any business, with the reason. An industry starter (a mining shutdown) never leads.
 */
class ForYourBusinessTest extends TestCase
{
    use RefreshDatabase;

    private const PERSON = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';

    private const ACME = '11111111-1111-4111-8111-111111111111';

    private User $user;

    private Team $acme;

    /** @var array<string, mixed>|null */
    private ?array $journey = ['stage' => 'manage', 'stage_name' => 'Manage', 'level' => 3, 'level_name' => 'Running the business'];

    private bool $allowed = true;

    private bool $unreachable = false;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-07 09:00:00');

        config(['dotconnect.enabled' => true, 'dotconnect.platform' => 'projects', 'dotconnect.hub' => 'https://hub.test']);

        $this->user = User::factory()->withPersonalTeam()->create(['infodot_user_uuid' => self::PERSON]);
        $this->acme = Team::factory()->create(['name' => 'Acme (Pty) Ltd', 'personal_team' => false, 'user_id' => $this->user->id]);
        $this->acme->forceFill(['infodot_team_uuid' => self::ACME])->save();
        $this->acme->users()->attach($this->user, ['role' => 'admin']);
        $this->user->forceFill(['current_team_id' => $this->acme->id])->save();

        $this->mock(PersonContext::class, function ($mock) {
            $entry = fn () => ['uuid' => self::ACME, 'name' => 'Acme (Pty) Ltd', 'role' => 'owner',
                'access' => ['allowed' => $this->allowed, 'reason' => $this->allowed ? null : 'not_activated'],
                ...($this->allowed ? ['profile' => ['trading_name' => 'Acme Trading', ...($this->journey === null ? [] : ['journey' => $this->journey])]] : [])];
            $mock->shouldReceive('for')->andReturnUsing(function (string $person) use ($entry) {
                if ($this->unreachable) {
                    throw new ConnectUnavailable('unreachable', 'InfoDot could not be reached.');
                }

                return $person === self::PERSON ? ['person' => ['status' => 'active'], 'companies' => [$entry()], 'active_company_uuid' => self::ACME] : null;
            });
            $mock->shouldReceive('company')->andReturnUsing(function (string $person, string $company) use ($entry) {
                if ($this->unreachable) {
                    throw new ConnectUnavailable('unreachable', 'InfoDot could not be reached.');
                }

                return $person === self::PERSON && $company === self::ACME ? $entry() : null;
            });
        });

        $this->actingAs($this->user);
    }

    /** @return list<string>|null */
    private function refs(): ?array
    {
        $forYou = app(TemplateChoices::class)->for($this->acme, $this->user)['forYou'];

        return $forYou === null ? null : array_column($forYou['templates'], 'ref');
    }

    public function test_every_starter_is_tagged_and_only_starters_for_any_business_lead(): void
    {
        foreach (StarterTemplates::all() as $key => $t) {
            $this->assertNotSame([], $t['stages'], $key);
            $this->assertSame([], array_diff($t['stages'], StarterTemplates::STAGES), $key);
        }

        $this->assertSame(['marketing-campaign', 'product-launch', 'client-engagement'], StarterTemplates::forStage('start'));
        $this->assertSame(['lean-improvement', 'client-engagement'], StarterTemplates::forStage('manage'));
        $this->assertSame(['marketing-campaign', 'product-launch'], StarterTemplates::forStage('grow'));
        foreach (StarterTemplates::STAGES as $stage) {
            foreach (StarterTemplates::forStage($stage) as $key) {
                $this->assertContains(StarterTemplates::all()[$key]['industry'], StarterTemplates::ANY_BUSINESS);
            }
        }
    }

    public function test_the_new_project_screen_leads_with_the_stage_and_says_why_listing_each_starter_once(): void
    {
        $html = Livewire::test(CreateProject::class)
            ->assertSee('For your business')
            ->assertSee('Acme (Pty) Ltd is in the Manage stage on InfoDot (level 3, Running the business): running the business well every day. These starters fit any kind of business.')
            ->html();
        $this->assertSame(1, substr_count($html, 'value="starter:lean-improvement"'));
        $this->assertLessThan(strpos($html, 'Mining and natural resources'), strpos($html, 'For your business'));

        Livewire::test(CreateProject::class)->set('find', 'shutdown')->assertDontSee('For your business');

        $this->journey = ['stage' => 'start', 'stage_name' => 'Start'];
        Livewire::test(CreateProject::class)->assertSee('Acme (Pty) Ltd is in the Start stage on InfoDot: from an idea to a business that trades.');
    }

    public function test_a_starter_shown_for_your_business_is_not_repeated_under_recently_used(): void
    {
        Livewire::test(CreateProject::class)->set('source', 'starter:lean-improvement')->set('name', 'Faster packing')->call('save')->assertHasNoErrors();
        Livewire::test(CreateProject::class)->set('source', 'starter:shutdown')->set('name', 'Kiln')->call('save')->assertHasNoErrors();

        $html = Livewire::test(CreateProject::class)->assertSee('Recently used')->html();
        $this->assertSame(1, substr_count($html, 'value="starter:lean-improvement"'));
        $this->assertSame(1, substr_count($html, 'value="starter:shutdown"'));
    }

    public function test_the_templates_page_shows_the_row_with_use_links(): void
    {
        $this->get(route('templates.index'))->assertOk()->assertSee('For your business')
            ->assertSee(route('projects.create', ['template' => 'starter:lean-improvement']), false);
        Livewire::test(Library::class)->set('find', 'client')->assertDontSee('For your business');
    }

    public function test_there_is_no_row_when_the_stage_is_not_known_or_infodot_does_not_give_it(): void
    {
        $this->assertSame(['starter:lean-improvement', 'starter:client-engagement'], $this->refs());

        $this->journey = null;
        $this->assertNull($this->refs());

        $this->journey = ['stage' => 'retire', 'stage_name' => 'Retire'];
        $this->assertNull($this->refs());

        $this->journey = ['stage' => 'grow', 'stage_name' => 'Grow'];
        $this->allowed = false;
        $this->assertNull($this->refs());

        $this->allowed = true;
        $this->unreachable = true;
        $this->assertNull($this->refs());
        Livewire::test(CreateProject::class)->assertOk()->assertDontSee('For your business')->assertSee('Planned maintenance shutdown');
    }

    public function test_there_is_no_row_in_a_personal_team_or_with_connect_off(): void
    {
        $personal = $this->user->personalTeam();
        $this->assertNull(app(TemplateChoices::class)->for($personal, $this->user)['forYou']);

        config(['dotconnect.enabled' => false]);
        $this->assertNull($this->refs());
    }
}
