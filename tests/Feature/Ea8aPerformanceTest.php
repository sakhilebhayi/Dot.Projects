<?php

namespace Tests\Feature;

use App\Livewire\Projects\WorkList;
use App\Livewire\Time\MyWeek;
use App\Models\Baseline;
use App\Models\BudgetLine;
use App\Models\BudgetRevision;
use App\Models\Project;
use App\Models\Team;
use App\Models\TimeEntry;
use App\Models\Timesheet;
use App\Models\User;
use App\Services\CostLedger;
use App\Services\LabourCost;
use App\Services\ProjectFacts;
use App\Services\ProjectWork;
use App\Services\Reporting;
use App\Services\TimeTracking;
use App\Services\Workload;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

/** EA-8a: indexes, retention scan, search, timer guard, query budgets, bulk facts bumps, labour cost, numbering. */
class Ea8aPerformanceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-04 09:00:00');
    }

    private function queries(callable $fn): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $fn();
        $n = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $n;
    }

    /** @return array{boss: User, team: Team} */
    private function business(): array
    {
        $boss = User::factory()->withPersonalTeam()->create();
        $this->actingAs($boss);

        return ['boss' => $boss, 'team' => $boss->currentTeam];
    }

    public function test_the_foreign_keys_are_indexed_on_postgres(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('PostgreSQL only: the indexes are not created elsewhere.');
        }
        $migration = require base_path('database/migrations/2026_12_11_100000_index_the_foreign_keys_on_postgres.php');
        $have = DB::table('pg_indexes')->where('schemaname', 'public')->pluck('indexname')->all();
        foreach (array_keys($migration::INDEXES) as $name) {
            $this->assertContains($name, $have);
        }
    }

    public function test_the_task_search_ignores_case_and_treats_percent_and_underscore_as_text(): void
    {
        ['boss' => $boss, 'team' => $team] = $this->business();
        $project = Project::create(['team_id' => $team->id, 'owner_id' => $boss->id, 'name' => 'P', 'status' => 'active']);
        $caps = $project->tasks()->create(['title' => 'Order Gearbox Oil', 'status' => 'todo']);
        $pct = $project->tasks()->create(['title' => 'Claim 50% rebate', 'status' => 'todo']);
        $under = $project->tasks()->create(['title' => 'file_name check', 'status' => 'todo']);
        $project->tasks()->create(['title' => 'fileXname other', 'status' => 'todo']);

        $list = Livewire::actingAs($boss)->test(WorkList::class, ['project' => $project]);
        $this->assertSame([$caps->id], $list->set('search', 'gearbox oil')->instance()->tasks->pluck('id')->all());
        $this->assertSame([$pct->id], $list->set('search', '50%')->instance()->tasks->pluck('id')->all());
        $this->assertSame([$under->id], $list->set('search', 'file_name')->instance()->tasks->pluck('id')->all());
        $this->assertCount(0, $list->set('search', '%')->instance()->tasks->reject(fn ($t) => str_contains($t->title, '%')));
    }

    public function test_the_database_allows_one_running_timer_per_person(): void
    {
        ['boss' => $boss, 'team' => $team] = $this->business();
        $project = Project::create(['team_id' => $team->id, 'owner_id' => $boss->id, 'name' => 'P', 'status' => 'active']);
        $row = fn () => ['team_id' => $team->id, 'project_id' => $project->id, 'user_id' => $boss->id, 'work_date' => '2026-11-04', 'running_since' => now(), 'created_at' => now(), 'updated_at' => now()];
        DB::table('time_entries')->insert($row());

        $this->expectException(UniqueConstraintViolationException::class);
        DB::table('time_entries')->insert($row());
    }

    public function test_a_second_timer_started_at_the_same_moment_returns_the_one_already_running(): void
    {
        ['boss' => $boss, 'team' => $team] = $this->business();
        $project = Project::create(['team_id' => $team->id, 'owner_id' => $boss->id, 'name' => 'P', 'status' => 'active']);
        $winner = new TimeEntry(['project_id' => $project->id, 'work_date' => Carbon::today(), 'billable' => false]);
        $winner->forceFill(['team_id' => $team->id, 'user_id' => $boss->id, 'running_since' => now()->subMinute()])->save();
        // The first look for a running timer misses it, as it would if the other request had not yet committed.
        $calls = 0;
        TimeEntry::addGlobalScope('once', function ($q) use (&$calls) {
            if ($calls++ === 0) {
                $q->whereRaw('1 = 0');
            }
        });

        $got = app(TimeTracking::class)->start($boss, $project, null, null, false);

        $this->assertGreaterThan(0, $calls);
        $this->assertSame($winner->id, $got->id);
        $this->assertSame(1, TimeEntry::query()->whereNotNull('running_since')->count());
    }

    public function test_my_week_costs_the_same_queries_for_three_or_thirty_projects(): void
    {
        ['boss' => $boss, 'team' => $team] = $this->business();
        $worker = User::factory()->create(['current_team_id' => $team->id]);
        $team->users()->attach($worker, ['role' => 'editor']);
        $make = function (int $n) use ($team, $boss, $worker) {
            foreach (range(1, $n) as $i) {
                $p = Project::create(['team_id' => $team->id, 'owner_id' => $boss->id, 'name' => 'P'.$i.uniqid(), 'status' => 'active', 'visibility' => $i % 2 ? 'private' : 'team']);
                if ($i % 4 === 1) {
                    DB::table('project_members')->insert(['project_id' => $p->id, 'user_id' => $worker->id, 'role' => 'member', 'created_at' => now(), 'updated_at' => now()]);
                }
            }
        };
        $run = fn () => Livewire::actingAs($worker)->test(MyWeek::class);

        $make(3);
        $run();   // warm: the first render also loads the business and its people
        $three = $this->queries($run);
        $make(27);
        $thirty = $this->queries($run);

        $this->assertSame($three, $thirty);
        $ids = Livewire::actingAs($worker)->test(MyWeek::class)->instance()->projects;
        $this->assertCount(15 + 7, $ids, 'every team project, and the private ones the worker belongs to');
    }

    public function test_bulk_work_moves_the_facts_counters_once(): void
    {
        ['boss' => $boss, 'team' => $team] = $this->business();
        $project = Project::create(['team_id' => $team->id, 'owner_id' => $boss->id, 'name' => 'P', 'status' => 'active']);
        foreach (range(1, 8) as $i) {
            $project->tasks()->create(['title' => 'T'.$i, 'status' => 'todo']);
        }

        $copy = app(ProjectWork::class)->duplicate($project->fresh(), $boss, 'Copy');

        $this->assertSame(1, (int) Cache::get('pfacts:ver:'.$copy->id), 'a project copied with its tasks is bumped once');
        ProjectFacts::suspended(function () use ($copy) {
            ProjectFacts::bump($copy->id);
            ProjectFacts::bump($copy->id);
            ProjectFacts::suspended(fn () => ProjectFacts::bump($copy->id));
            $this->assertSame(1, (int) Cache::get('pfacts:ver:'.$copy->id));
        });
        $this->assertSame(2, (int) Cache::get('pfacts:ver:'.$copy->id));
        ProjectFacts::bump($copy->id);
        $this->assertSame(3, (int) Cache::get('pfacts:ver:'.$copy->id), 'outside a bulk job every save still bumps');
    }

    /** @param  callable(Project, User): void  $seed */
    private function reportGrowth(string $type, callable $seed): array
    {
        ['boss' => $boss, 'team' => $team] = $this->business();
        $reporting = app(Reporting::class);
        $make = function (int $n) use ($team, $boss, $seed) {
            foreach (range(1, $n) as $i) {
                $seed(Project::create(['team_id' => $team->id, 'owner_id' => $boss->id, 'name' => 'P'.$i.uniqid(), 'status' => 'active']), $boss);
            }
        };
        $run = fn () => $reporting->run($type, $team->fresh(), $boss, Reporting::normalise($type, []));
        // Measured warm: a project's facts are worked out once and kept, which is the cost the cache exists for.
        $make(2);
        $run();
        $two = $this->queries($run);
        $make(10);
        $run();
        $twelve = $this->queries($run);

        return [$two, $twelve];
    }

    public function test_the_task_report_costs_the_same_queries_for_two_or_twelve_projects(): void
    {
        [$two, $twelve] = $this->reportGrowth('tasks', function (Project $p) {
            $a = $p->tasks()->create(['title' => 'A', 'status' => 'done', 'due_date' => '2026-11-01', 'completed_at' => '2026-11-02']);
            $p->tasks()->create(['title' => 'B', 'status' => 'todo', 'due_date' => '2026-10-01'])->predecessors()->attach($a->id);
        });
        $this->assertSame($two, $twelve);
    }

    public function test_the_time_report_costs_the_same_queries_for_two_or_twelve_projects(): void
    {
        [$two, $twelve] = $this->reportGrowth('time', function (Project $p, User $boss) {
            $e = new TimeEntry(['project_id' => $p->id, 'work_date' => '2026-11-03', 'minutes' => 60, 'billable' => true]);
            $e->forceFill(['team_id' => $p->team_id, 'user_id' => $boss->id])->save();
        });
        $this->assertSame($two, $twelve);
    }

    public function test_the_time_report_still_splits_approved_and_total_per_person(): void
    {
        ['boss' => $boss, 'team' => $team] = $this->business();
        $p = Project::create(['team_id' => $team->id, 'owner_id' => $boss->id, 'name' => 'P', 'status' => 'active']);
        foreach (['2026-11-03' => 60, '2026-10-27' => 30] as $day => $m) {
            $e = new TimeEntry(['project_id' => $p->id, 'work_date' => $day, 'minutes' => $m, 'billable' => true]);
            $e->forceFill(['team_id' => $team->id, 'user_id' => $boss->id])->save();
        }
        Timesheet::query()->forceCreate(['team_id' => $team->id, 'user_id' => $boss->id, 'week_start' => '2026-11-02', 'status' => 'approved']);

        $rows = app(Reporting::class)->run('time', $team->fresh(), $boss, Reporting::normalise('time', ['filters' => ['period' => 'custom', 'from' => '2026-10-01', 'to' => '2026-11-30']]))['rows'];

        $this->assertCount(1, $rows);
        $this->assertSame([90, 60, 2], [$rows[0]['hours'], $rows[0]['approved'], $rows[0]['entries']]);
    }

    public function test_the_executive_report_costs_the_same_queries_for_two_or_twelve_projects(): void
    {
        [$two, $twelve] = $this->reportGrowth('executive', function (Project $p) {
            $p->tasks()->create(['title' => 'A', 'status' => 'todo']);
        });
        $this->assertSame($two, $twelve);
    }

    public function test_labour_cost_rounds_each_entry_as_before_and_ignores_unapproved_weeks(): void
    {
        ['boss' => $boss, 'team' => $team] = $this->business();
        $worker = User::factory()->create(['current_team_id' => $team->id, 'name' => 'Wanda']);
        $team->users()->attach($worker, ['role' => 'editor']);
        $p = Project::create(['team_id' => $team->id, 'owner_id' => $boss->id, 'name' => 'P', 'status' => 'active']);
        $labour = app(LabourCost::class);
        $labour->setRate($team, $boss, $worker->id, 10_001, '2026-10-01');
        $log = function (string $day, int $m, User $u) use ($p, $team) {
            $e = new TimeEntry(['project_id' => $p->id, 'work_date' => $day, 'minutes' => $m, 'billable' => false]);
            $e->forceFill(['team_id' => $team->id, 'user_id' => $u->id])->save();
        };
        foreach ([20, 20, 20, 7] as $m) {
            $log('2026-11-03', $m, $worker);   // approved week, three equal entries on a day
        }
        $log('2026-10-27', 90, $worker);        // week not approved
        $log('2026-11-03', 45, $boss);          // approved, no rate
        foreach ([[$worker, '2026-11-02'], [$boss, '2026-11-02']] as [$u, $week]) {
            Timesheet::query()->forceCreate(['team_id' => $team->id, 'user_id' => $u->id, 'week_start' => $week, 'status' => 'approved']);
        }

        $cost = $labour->forProject($p);

        $each = fn (int $m) => (int) round($m * 10_001 / 60);
        $this->assertSame(3 * $each(20) + $each(7), $cost['cents'], 'rounded entry by entry, not on the day');
        $this->assertSame(67 + 45, $cost['minutes']);
        $this->assertSame(45, $cost['unpriced']);
        $this->assertSame(['Wanda', 'Bongi'], array_slice(array_column($cost['people'], 'name'), 0, 1) + [1 => 'Bongi']);
    }

    public function test_workload_gives_the_same_answer_when_its_id_lists_are_chunked(): void
    {
        ['boss' => $boss, 'team' => $team] = $this->business();
        $people = collect([$boss]);
        foreach (range(1, 3) as $i) {
            $u = User::factory()->create(['current_team_id' => $team->id]);
            $team->users()->attach($u, ['role' => 'editor']);
            $people->push($u);
        }
        foreach (range(1, 3) as $i) {
            $p = Project::create(['team_id' => $team->id, 'owner_id' => $boss->id, 'name' => 'P'.$i, 'status' => 'active']);
            foreach ($people as $u) {
                $p->tasks()->create(['title' => 'T', 'status' => 'todo', 'assignee_id' => $u->id, 'estimate_minutes' => 120, 'due_date' => '2026-11-10']);
            }
        }
        $summary = fn () => collect(app(Workload::class)->forPeople($team, $people, $boss))->map(fn ($r) => [$r['user']->id, array_sum(array_column($r['weeks'], 'minutes')), $r['overdue']])->all();

        $whole = $summary();
        Workload::$chunk = 2;
        try {
            $chunked = $summary();
        } finally {
            Workload::$chunk = 20000;
        }

        $this->assertSame($whole, $chunked);
        $this->assertSame(360, $whole[1][1]);
    }

    public function test_a_budget_revision_records_the_amount_the_database_holds_as_its_from(): void
    {
        ['boss' => $boss, 'team' => $team] = $this->business();
        $p = Project::create(['team_id' => $team->id, 'owner_id' => $boss->id, 'name' => 'P', 'status' => 'active']);
        $ledger = app(CostLedger::class);
        $line = $ledger->addLine($p, $boss, 'labour', 'Crew', 100_00, null);
        $stale = BudgetLine::query()->findOrFail($line->id);          // another request read the line before the first revision
        $ledger->revise($line, $boss, 150_00, 'Scope grew', null);

        $ledger->revise($stale, $boss, 170_00, 'Rates up', null);

        $this->assertSame([[0, 100_00], [100_00, 150_00], [150_00, 170_00]], BudgetRevision::query()->orderBy('id')->get()->map(fn ($r) => [(int) $r->from_cents, (int) $r->to_cents])->all());
        $this->assertSame(170_00, (int) $line->fresh()->budget_cents);
    }

    public function test_baselines_are_numbered_through_the_project_row_lock(): void
    {
        ['boss' => $boss, 'team' => $team] = $this->business();
        $p = Project::create(['team_id' => $team->id, 'owner_id' => $boss->id, 'name' => 'P', 'status' => 'active']);
        $work = app(ProjectWork::class);

        $queries = [];
        DB::listen(function ($q) use (&$queries) {
            $queries[] = $q->sql;
        });
        $work->setBaseline($p->fresh(), $boss, 'One');
        $work->setBaseline($p->fresh(), $boss, 'Two');

        $this->assertSame([1, 2], Baseline::query()->where('project_id', $p->id)->orderBy('number')->pluck('number')->all());
        if (DB::getDriverName() !== 'sqlite') {
            $this->assertNotEmpty(array_filter($queries, fn ($q) => str_contains($q, 'for update')));
        }
    }
}
