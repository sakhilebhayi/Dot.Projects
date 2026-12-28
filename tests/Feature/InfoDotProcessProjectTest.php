<?php

namespace Tests\Feature;

use App\Livewire\Projects\ProjectBoard;
use App\Livewire\Projects\ProjectSettings;
use App\Models\Project;
use App\Models\ProjectsInfoDotWork;
use App\Models\Team;
use App\Models\User;
use Dot\Connect\Tests\Support\FakeHub;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Work contract 0.4.2 in Dot.Projects (actionable workflows W2): a process step in InfoDot becomes one project here, from
 * the step itself or a starter template, named after the step, owned by the person the step is given to, in the business.
 * It is finished when the project is closed, and InfoDot hears when it is closed, archived, restored or deleted.
 */
class InfoDotProcessProjectTest extends TestCase
{
    use RefreshDatabase;

    private const COMPANY = '11111111-1111-4111-8111-111111111111';

    private const OWNER = '22222222-2222-4222-8222-222222222222';

    private const WRITER = '33333333-3333-4333-8333-333333333333';

    private const READER = '44444444-4444-4444-8444-444444444444';

    private FakeHub $hub;

    private Team $team;

    private User $owner;

    private User $writer;

    private string $source;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();

        config([
            'ecosystem.infodot.entitlement_check' => false,
            'dotconnect.enabled' => true,
            'dotconnect.platform' => 'projects',
            'dotconnect.hub' => FakeHub::URL,
            'dotconnect.secret' => Str::random(40),
        ]);

        $this->hub = (new FakeHub)->install();

        $this->owner = User::factory()->withPersonalTeam()->create(['infodot_user_uuid' => self::OWNER]);
        $this->team = Team::factory()->create(['user_id' => $this->owner->id, 'personal_team' => false, 'name' => 'Northwind', 'infodot_team_uuid' => self::COMPANY]);
        $this->owner->forceFill(['current_team_id' => $this->team->id])->save();

        $this->writer = User::factory()->withPersonalTeam()->create(['infodot_user_uuid' => self::WRITER]);
        $this->team->users()->attach($this->writer, ['role' => 'editor']);
        $this->writer->forceFill(['current_team_id' => $this->team->id])->save();
        $reader = User::factory()->withPersonalTeam()->create(['infodot_user_uuid' => self::READER]);
        $this->team->users()->attach($reader, ['role' => 'viewer']);

        $this->says(self::OWNER, 'Olu', 'owner');
        $this->says(self::WRITER, 'Thandi', 'editor');
        $this->says(self::READER, 'Ravi', 'viewer');
        $this->source = 'infodot:process-step:'.Str::uuid();
    }

    /** What InfoDot says about a person in Northwind. */
    private function says(string $uuid, string $name, string $role): void
    {
        $this->hub->people[$uuid] = [
            'contract' => 1, 'platform' => 'projects',
            'person' => ['uuid' => $uuid, 'status' => 'active', 'name' => $name, 'email' => Str::lower($name).'@example.test', 'email_verified' => true],
            'active_company_uuid' => self::COMPANY,
            'companies' => [['uuid' => self::COMPANY, 'name' => 'Northwind', 'personal' => false, 'role' => $role, 'infodot_role' => $role === 'owner' ? 'owner' : 'member',
                'access' => ['allowed' => true, 'reason' => null]]],
        ];
    }

    /** @param  array<string, mixed>  $order */
    private function send(string $for = self::OWNER, array $order = [], string $company = self::COMPANY): TestResponse
    {
        $pass = $this->hub->pass(['aud' => 'projects', 'sub' => $for, 'use' => 'on_behalf', 'company' => $company, 'role' => 'owner', 'scope' => 'work.create']);

        return $this->withToken($pass)->postJson('/api/connect/v1/work', array_filter($order + [
            'source' => $this->source,
            'kind' => 'marketing-campaign',
            'title' => 'Launch the winter promotion',
            'instructions' => 'Plan the promotion with the sales lead and agree the budget first.',
            'assignee' => self::WRITER,
            'link' => 'https://infodot.test/business/x/processes/runs/1#step-2',
            'context' => 'Growing sales (step 3)',
        ], fn ($value) => $value !== null));
    }

    private function project(): Project
    {
        return Project::withoutTeamScope(fn () => Project::query()->latest('id')->firstOrFail());
    }

    public function test_a_step_makes_one_project_from_the_starter_named_after_the_step(): void
    {
        $first = $this->send()->assertCreated()->assertJson(['source' => $this->source, 'status' => 'open']);
        $this->send()->assertCreated();

        $this->assertSame(1, Project::withoutTeamScope(fn () => Project::query()->count()), 'A step sent twice makes one project.');
        $this->assertSame(1, ProjectsInfoDotWork::count());

        $project = $this->project();
        $this->assertSame('Launch the winter promotion', $project->name);
        $this->assertSame($this->team->id, $project->team_id, 'Made in the business the step belongs to.');
        $this->assertSame($this->writer->id, $project->owner_id, 'It belongs to the person the step is given to.');
        $this->assertSame('planning', $project->status);
        $this->assertGreaterThan(0, $project->tasks()->count(), 'The starter\'s plan comes with it.');
        $first->assertJson(['ref' => (string) $project->id, 'url' => route('projects.show', $project)]);
    }

    public function test_a_project_from_the_step_carries_its_instructions_and_checklist_under_one_milestone(): void
    {
        $this->send(order: ['kind' => 'project', 'checklist' => ['Agree the budget', ' ', 'Brief the designer'], 'due_on' => '2027-01-31'])->assertCreated();

        $project = $this->project();
        $this->assertSame('Plan the promotion with the sales lead and agree the budget first.', $project->description);
        $this->assertSame('2027-01-31', $project->due_date?->toDateString());
        $this->assertSame(['Launch the winter promotion'], $project->milestones()->pluck('title')->all());
        $this->assertSame(['Agree the budget', 'Brief the designer'], $project->tasks()->orderBy('id')->pluck('title')->all());
        $this->assertSame(2, $project->milestones()->first()->tasks()->count(), 'Every task is under the milestone, so finishing them leads to closing.');
    }

    public function test_with_no_checklist_the_step_itself_is_the_one_task(): void
    {
        $this->send(order: ['kind' => 'project'])->assertCreated();

        $this->assertSame(['Launch the winter promotion'], $this->project()->tasks()->pluck('title')->all());
    }

    public function test_finishing_the_work_and_closing_the_project_finishes_the_step(): void
    {
        $this->send(order: ['kind' => 'project', 'checklist' => ['Agree the budget', 'Brief the designer']])->assertCreated();
        $project = $this->project();

        $board = Livewire::actingAs($this->writer)->test(ProjectBoard::class, ['project' => $project])
            ->assertSee('This project is a step of a business process in InfoDot: Growing sales (step 3).')
            ->assertSee('https://infodot.test/business/x/processes/runs/1#step-2', false)->assertSee('Help with this step')->assertSee($this->help(), false);

        foreach ($project->tasks()->pluck('id') as $id) {
            $board->call('moveTask', $id, 'done');
        }
        app()->terminate();
        $this->assertSame('pending_closure_approval', $project->fresh()->status);
        $this->assertSame('started', end($this->hub->workUpdates)['status'], 'Waiting for its owner to close it is still under way.');

        $board->call('confirmProjectClosure');
        app()->terminate();

        $done = end($this->hub->workUpdates);
        $this->assertSame($this->source, $done['source']);
        $this->assertSame('done', $done['status']);
        $this->assertSame(self::WRITER, $done['done_by']);
        $this->assertNotNull($done['done_at']);
    }

    public function test_archiving_hands_the_step_back_and_restoring_opens_it_again(): void
    {
        $this->send()->assertCreated();

        Livewire::actingAs($this->writer)->test(ProjectSettings::class, ['project' => $this->project()])->call('archive');
        app()->terminate();
        $this->assertSame('cancelled', end($this->hub->workUpdates)['status']);

        Livewire::actingAs($this->writer)->test(ProjectSettings::class, ['project' => $this->project()])->call('restore');
        app()->terminate();
        $this->assertSame('open', end($this->hub->workUpdates)['status']);
    }

    public function test_deleting_the_project_hands_the_step_back(): void
    {
        $this->send()->assertCreated();

        $this->project()->delete();
        app()->terminate();

        $this->assertSame('cancelled', end($this->hub->workUpdates)['status']);
        $this->assertSame(1, ProjectsInfoDotWork::count(), 'The step\'s row stays, so the step still reads as cancelled.');
    }

    public function test_refusals_make_nothing(): void
    {
        $this->send(self::READER)->assertStatus(422)->assertJsonPath('reason', 'not_allowed');
        $this->send(order: ['assignee' => self::READER])->assertStatus(422)->assertJsonPath('reason', 'assignee_not_allowed');
        $this->send(order: ['assignee' => '55555555-5555-4555-8555-555555555555'])->assertStatus(422)->assertJsonPath('reason', 'assignee_not_in_company');
        $this->send(order: ['kind' => 'no-such-starter'])->assertStatus(422)->assertJsonPath('reason', 'kind_unknown');
        $this->send(company: '99999999-9999-4999-8999-999999999999')->assertStatus(422)->assertJsonPath('reason', 'company_not_here');

        $this->assertSame(0, Project::withoutTeamScope(fn () => Project::query()->count()));
        $this->assertSame(0, ProjectsInfoDotWork::count());
    }

    public function test_with_nobody_named_the_project_belongs_to_whoever_started_the_run(): void
    {
        $this->send(order: ['assignee' => null])->assertCreated();

        $this->assertSame($this->owner->id, $this->project()->owner_id);
    }

    public function test_the_status_check_answers_for_this_business_only(): void
    {
        $this->send()->assertCreated();
        $pass = $this->hub->pass(['aud' => 'projects', 'scope' => 'work.read']);

        $this->withToken($pass)->postJson('/api/connect/v1/work/status', ['company' => self::COMPANY, 'sources' => [$this->source]])
            ->assertOk()->assertJsonPath("work.{$this->source}.status", 'open');
        $this->withToken($pass)->postJson('/api/connect/v1/work/status', ['company' => '99999999-9999-4999-8999-999999999999', 'sources' => [$this->source]])
            ->assertOk()->assertJsonPath('work', []);
    }

    public function test_only_a_step_from_infodot_has_help(): void
    {
        $this->send()->assertCreated();
        $work = ProjectsInfoDotWork::where('source', $this->source)->firstOrFail();
        $this->assertSame($this->help(), $work->stepHelpUrl());

        foreach ([['link' => null], ['link' => 'http://infodot.test/x'], ['link' => 'javascript:alert(1)'], ['source' => 'brain:action:'.Str::uuid()]] as $change) {
            $this->assertNull((clone $work)->forceFill($change)->stepHelpUrl());
        }
    }

    private function help(): string
    {
        return 'https://infodot.test/steps/'.Str::afterLast($this->source, ':').'/help';
    }
}
