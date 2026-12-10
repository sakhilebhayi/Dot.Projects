<?php

namespace Tests\Feature;

use App\Models\AutomationApproval;
use App\Models\AutomationRule;
use App\Models\AutomationRun;
use App\Models\Milestone;
use App\Models\Project;
use App\Models\ProjectTask;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Business workspace W4: each company linked to InfoDot gets one complete report of its waiting project work, and every item goes to one
 * person only (the assignee, the project's owner, or the person asked to approve), never to the whole company.
 */
class ReportActivityToInfoDotTest extends TestCase
{
    use RefreshDatabase;

    private const HUB = 'https://hub.test';

    private const COMPANY = '11111111-1111-4111-8111-111111111111';

    private const OWNER = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';

    private const MEMBER = 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb';

    /** @var list<array<string, mixed>> */
    private array $reports = [];

    private bool $hubDown = false;

    protected function setUp(): void
    {
        parent::setUp();
        config(['dotconnect.enabled' => true, 'dotconnect.platform' => 'projects', 'dotconnect.hub' => self::HUB, 'dotconnect.secret' => Str::random(40)]);
        $this->travelTo(now()->setDate(2026, 12, 10)->setTime(10, 0));

        Http::fake([self::HUB.'/api/connect/v1/activity' => function (Request $request) {
            if ($this->hubDown) {
                return Http::response(null, 500);
            }
            $this->reports[] = $request->data() + ['_platform' => $request->header('X-Dot-Platform')[0] ?? null];

            return Http::response(['saved' => count($request['items'])]);
        }]);
    }

    private function user(?string $uuid): User
    {
        $user = User::factory()->create();
        $user->forceFill(['infodot_user_uuid' => $uuid])->save();

        return $user;
    }

    private function company(User $owner, ?string $uuid = self::COMPANY): Team
    {
        return Team::forceCreate(['user_id' => $owner->id, 'name' => 'Acme '.Str::random(4), 'personal_team' => false, 'infodot_team_uuid' => $uuid]);
    }

    private function project(Team $team, User $owner, string $name, array $over = []): Project
    {
        return Project::withoutTeamScope(fn () => Project::create($over + ['team_id' => $team->id, 'owner_id' => $owner->id, 'name' => $name, 'status' => 'active']));
    }

    private function task(Project $project, string $title, ?string $due, ?User $assignee = null, string $status = 'todo'): ProjectTask
    {
        return ProjectTask::create(['project_id' => $project->id, 'title' => $title, 'status' => $status, 'priority' => 'medium', 'due_date' => $due, 'assignee_id' => $assignee?->id]);
    }

    public function test_waiting_project_work_goes_to_one_person_each(): void
    {
        $owner = $this->user(self::OWNER);
        $member = $this->user(self::MEMBER);
        $unlinked = $this->user(null);
        $team = $this->company($owner);
        $kiln = $this->project($team, $owner, 'Kiln reline', ['visibility' => 'private']);

        $this->task($kiln, 'Order refractory bricks', '2026-12-08', $member);
        $this->task($kiln, 'Book the crane', '2026-12-10');
        $this->task($kiln, 'Seen only locally', '2026-12-09', $unlinked);
        $this->task($kiln, 'Already done', '2026-12-01', $member, 'done');
        $this->task($kiln, 'Later', '2026-12-20', $member);
        Milestone::create(['project_id' => $kiln->id, 'title' => 'Kiln cold', 'due_date' => '2026-12-09', 'status' => 'pending', 'sort_order' => 1]);
        Milestone::create(['project_id' => $kiln->id, 'title' => 'Kiln lit', 'due_date' => '2026-12-05', 'status' => 'completed', 'sort_order' => 2]);

        $rule = (new AutomationRule)->forceFill(['team_id' => $team->id, 'project_id' => $kiln->id, 'name' => 'Close-out sign-off', 'trigger' => 'task_status', 'params' => [], 'conditions' => [], 'actions' => []]);
        $rule->save();
        $run = (new AutomationRun)->forceFill(['team_id' => $team->id, 'rule_id' => $rule->id, 'project_id' => $kiln->id, 'key' => 'k1', 'status' => 'awaiting', 'steps' => []]);
        $run->save();
        AutomationApproval::create(['run_id' => $run->id, 'step' => 0, 'user_id' => $member->id, 'status' => 'pending', 'expires_at' => now()->addDay()]);
        AutomationApproval::create(['run_id' => $run->id, 'step' => 1, 'user_id' => $owner->id, 'status' => 'pending', 'expires_at' => now()->subHour()]);

        $archived = $this->project($team, $owner, 'Old site');
        Project::withoutTeamScope(fn () => $archived->forceFill(['archived_at' => now()->subDay()])->save());
        $this->task($archived, 'Hidden by archive', '2026-12-01', $member);

        $this->artisan('projects:report-activity')->assertSuccessful();

        $this->assertCount(1, $this->reports);
        $report = $this->reports[0];
        $this->assertSame([self::COMPANY, true, 'projects'], [$report['company'], $report['complete'], $report['_platform']]);

        $items = collect($report['items'])->keyBy('title');
        $this->assertSame([
            'Order refractory bricks in Kiln reline',
            'Book the crane in Kiln reline',
            'Milestone Kiln cold in Kiln reline',
            'Approve the step in Close-out sign-off',
        ], $items->keys()->all());
        $this->assertSame(['Overdue since 8 Dec', 'high', 'person', self::MEMBER], array_values(array_intersect_key($items['Order refractory bricks in Kiln reline'], array_flip(['what', 'priority', 'audience', 'person']))));
        $this->assertSame(['Due today', self::OWNER], [$items['Book the crane in Kiln reline']['what'], $items['Book the crane in Kiln reline']['person']]);
        $this->assertSame(['Overdue since 9 Dec', self::OWNER], [$items['Milestone Kiln cold in Kiln reline']['what'], $items['Milestone Kiln cold in Kiln reline']['person']]);
        $this->assertSame(self::MEMBER, $items['Approve the step in Close-out sign-off']['person']);
        $this->assertSame(['person'], $items->pluck('audience')->unique()->values()->all());
    }

    public function test_each_company_gets_only_its_own_work_and_unlinked_teams_are_left_out(): void
    {
        $owner = $this->user(self::OWNER);
        $acme = $this->company($owner);
        $other = $this->company($owner, '22222222-2222-4222-8222-222222222222');
        $this->task($this->project($other, $owner, 'Globex fit-out'), 'Paint the office', '2026-12-09', $owner);
        $this->task($this->project($this->company($owner, null), $owner, 'Unlinked'), 'Never sent', '2026-12-09', $owner);

        $this->artisan('projects:report-activity')->assertSuccessful();

        $this->assertCount(2, $this->reports);
        $byCompany = collect($this->reports)->keyBy('company');
        $this->assertSame([], $byCompany[$acme->infodot_team_uuid]['items']);
        $this->assertSame(['Paint the office in Globex fit-out'], array_column($byCompany['22222222-2222-4222-8222-222222222222']['items'], 'title'));
    }

    public function test_nothing_is_sent_while_connect_is_off_and_an_unreachable_hub_does_not_fail_the_run(): void
    {
        $this->company($this->user(self::OWNER));
        config(['dotconnect.enabled' => false]);
        $this->artisan('projects:report-activity')->assertSuccessful();
        $this->assertSame([], $this->reports);

        config(['dotconnect.enabled' => true]);
        $this->hubDown = true;
        $this->artisan('projects:report-activity')->expectsOutputToContain('1 not reached')->assertSuccessful();
    }

    public function test_figures_count_team_projects_only_and_items_carry_kind_and_date(): void
    {
        $owner = $this->user('aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa');
        $team = $this->company($owner);
        $shop = $this->project($team, $owner, 'Shop fit', ['visibility' => 'team']);
        $secret = $this->project($team, $owner, 'Secret', ['visibility' => 'private']);
        $this->project($team, $owner, 'Planned', ['visibility' => 'team', 'status' => 'planning']);

        $this->task($shop, 'Paint', '2026-12-08', $owner);
        $this->task($shop, 'Lights', '2026-12-10', $owner);
        $this->task($secret, 'Hidden late', '2026-12-01', $owner);
        $done = $this->task($shop, 'Shelves', null, $owner, 'done');
        $done->forceFill(['completed_at' => '2026-12-08 12:00:00'])->save();
        Milestone::create(['project_id' => $shop->id, 'title' => 'Open', 'due_date' => '2026-12-12', 'status' => 'pending', 'sort_order' => 1]);
        Milestone::create(['project_id' => $secret->id, 'title' => 'Hidden', 'due_date' => '2026-12-11', 'status' => 'pending', 'sort_order' => 1]);

        $this->artisan('projects:report-activity')->assertSuccessful();
        $report = $this->reports[0];

        $figures = collect($report['summary'])->mapWithKeys(fn ($f) => [$f['label'] => $f['count']])->all();
        $this->assertSame(['Active projects' => 1, 'Tasks overdue' => 1, 'Milestones this week' => 1, 'Done this week' => 1], $figures);
        $this->assertTrue(collect($report['summary'])->every(fn ($f) => ! isset($f['audience'])));

        $items = collect($report['items'])->keyBy('title');
        $this->assertSame(['overdue', '2026-12-08'], [$items['Paint in Shop fit']['kind'], $items['Paint in Shop fit']['due']]);
        $this->assertSame(['due_today', '2026-12-10'], [$items['Lights in Shop fit']['kind'], $items['Lights in Shop fit']['due']]);
    }
}
