<?php

namespace Tests\Feature;

use App\Models\Concerns\TeamScopeBypass;
use App\Models\Project;
use App\Models\ProjectRisk;
use App\Models\ProjectTask;
use App\Models\Team;
use App\Models\User;
use Dot\Connect\Tests\Support\FakeHub;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * GET /api/connect/v1/summary: counts of the projects a person can see in a business, and never a project itself. A private
 * project counts only for the people who may see it.
 */
class ConnectProjectsSummaryTest extends TestCase
{
    use RefreshDatabase;

    private const COMPANY = '11111111-1111-4111-8111-111111111111';

    private const OWNER = '22222222-2222-4222-8222-222222222222';

    private const MEMBER = '33333333-3333-4333-8333-333333333333';

    private const STRANGER = '55555555-5555-4555-8555-555555555555';

    private FakeHub $hub;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        config(['ecosystem.infodot.entitlement_check' => false, 'dotconnect.enabled' => true, 'dotconnect.platform' => 'projects', 'dotconnect.hub' => FakeHub::URL, 'dotconnect.secret' => Str::random(40)]);
        $this->hub = (new FakeHub)->install();

        $owner = User::factory()->withPersonalTeam()->create(['infodot_user_uuid' => self::OWNER]);
        $team = Team::factory()->create(['user_id' => $owner->id, 'personal_team' => false, 'infodot_team_uuid' => self::COMPANY]);
        $member = User::factory()->withPersonalTeam()->create(['infodot_user_uuid' => self::MEMBER]);
        $team->users()->attach($member, ['role' => 'editor']);
        User::factory()->withPersonalTeam()->create(['infodot_user_uuid' => self::STRANGER]);

        TeamScopeBypass::run(function () use ($team, $owner) {
            $project = fn (array $at) => Project::query()->forceCreate($at + ['team_id' => $team->id, 'owner_id' => $owner->id, 'name' => 'Secret shop fit-out', 'status' => 'active', 'visibility' => 'team']);

            $late = $project(['due_date' => now()->subDays(5)]);
            $project(['status' => 'on_hold']);
            $project(['status' => 'completed', 'closure_reviewed_at' => now()->subDays(3)]);
            $project(['status' => 'completed', 'closure_reviewed_at' => now()->subDays(200)]);
            $project(['visibility' => 'private']);

            ProjectTask::query()->forceCreate(['project_id' => $late->id, 'title' => 'Order the counter', 'status' => 'todo', 'due_date' => now()->subDay()]);
            ProjectTask::query()->forceCreate(['project_id' => $late->id, 'title' => 'Paint', 'status' => 'todo']);
            ProjectTask::query()->forceCreate(['project_id' => $late->id, 'title' => 'Plan', 'status' => 'done']);
            ProjectRisk::query()->forceCreate(['project_id' => $late->id, 'number' => 1, 'title' => 'Landlord delay', 'probability' => 3, 'impact' => 3, 'status' => 'open']);
        });
    }

    private function ask(string $person, string $use = 'on_behalf')
    {
        $claims = ['aud' => 'projects', 'azp' => 'brain', 'sub' => $use === 'service' ? 'platform:brain' : $person, 'use' => $use, 'role' => 'editor', 'scope' => 'summary.read']
            + ($use === 'service' ? [] : ['company' => self::COMPANY]);

        return $this->withToken($this->hub->pass($claims))->getJson('/api/connect/v1/summary'.($use === 'service' ? '?company='.self::COMPANY : ''));
    }

    public function test_a_member_gets_counts_of_what_they_can_see_and_no_project(): void
    {
        $response = $this->ask(self::MEMBER)->assertOk()->assertJsonPath('company_uuid', self::COMPANY);

        $this->assertSame([
            'projects_open' => 2, 'projects_past_due' => 1, 'projects_on_hold' => 1, 'projects_waiting_for_closure_approval' => 0,
            'projects_completed_in_the_last_90_days' => 1, 'open_tasks_in_open_projects' => 2, 'overdue_tasks_in_open_projects' => 1,
            'live_risks_in_open_projects' => 1,
        ], $response->json('summary'));
        $this->assertStringNotContainsString('Secret shop', $response->getContent());
    }

    public function test_the_business_owner_also_counts_the_private_project(): void
    {
        $this->assertSame(3, $this->ask(self::OWNER)->assertOk()->json('summary.projects_open'));
    }

    public function test_nobody_outside_the_business_and_no_platform_acting_as_itself_gets_counts(): void
    {
        $this->ask(self::STRANGER)->assertNotFound();
        $this->ask(self::OWNER, 'service')->assertNotFound();
    }
}
