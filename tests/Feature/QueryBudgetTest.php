<?php

namespace Tests\Feature;

use App\Models\Project;
use App\Models\ProjectRisk;
use App\Models\User;
use App\Services\Reporting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** EA-5: query counts that must not grow with the size of a business (P-01..P-03). */
class QueryBudgetTest extends TestCase
{
    use RefreshDatabase;

    private function queries(callable $fn): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $fn();
        $n = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $n;
    }

    public function test_the_people_on_a_project_cost_the_same_queries_for_five_or_fifty_members(): void
    {
        $boss = User::factory()->withPersonalTeam()->create();
        $team = $boss->currentTeam;
        $this->actingAs($boss);
        $team->users()->attach(User::factory()->count(5)->create()->pluck('id')->mapWithKeys(fn ($id) => [$id => ['role' => 'editor']]));
        $open = Project::create(['team_id' => $team->id, 'owner_id' => $boss->id, 'name' => 'Open', 'status' => 'active']);
        $private = Project::create(['team_id' => $team->id, 'owner_id' => $boss->id, 'name' => 'Private', 'status' => 'active', 'visibility' => 'private']);

        $small = $this->queries(fn () => [$open->fresh()->people(), $private->fresh()->people()]);
        $team->users()->attach(User::factory()->count(45)->create()->pluck('id')->mapWithKeys(fn ($id) => [$id => ['role' => 'editor']]));
        $large = $this->queries(fn () => [$open->fresh()->people(), $private->fresh()->people()]);

        $this->assertSame($small, $large);
        $this->assertCount(51, $open->fresh()->people());
        $this->assertCount(1, $private->fresh()->people());
    }

    public function test_the_risk_report_costs_the_same_queries_for_two_or_twelve_projects(): void
    {
        $boss = User::factory()->withPersonalTeam()->create();
        $team = $boss->currentTeam;
        $this->actingAs($boss);
        $make = function (int $n) use ($team, $boss) {
            foreach (range(1, $n) as $i) {
                $p = Project::create(['team_id' => $team->id, 'owner_id' => $boss->id, 'name' => 'P'.$i.uniqid(), 'status' => 'active']);
                ProjectRisk::query()->forceCreate(['project_id' => $p->id, 'number' => 1, 'title' => 'R', 'probability' => 3, 'impact' => 3, 'status' => 'open', 'owner_id' => $boss->id]);
            }
        };
        $reporting = app(Reporting::class);
        $run = fn () => $reporting->run('risks', $team->fresh(), $boss, Reporting::normalise('risks', []));

        $make(2);
        $two = $this->queries($run);
        $make(10);
        $twelve = $this->queries($run);

        $this->assertSame($two, $twelve);
    }

    public function test_the_dashboard_list_is_bounded_and_says_so(): void
    {
        $boss = User::factory()->withPersonalTeam()->create();
        $this->actingAs($boss);
        $rows = [];
        foreach (range(1, 205) as $i) {
            $rows[] = ['team_id' => $boss->currentTeam->id, 'owner_id' => $boss->id, 'name' => 'Project '.$i, 'status' => 'active', 'visibility' => 'team', 'created_at' => now(), 'updated_at' => now()];
        }
        DB::table('projects')->insert($rows);

        $this->get(route('dashboard'))->assertOk()->assertSee('Showing the 200 most recent of 205 projects');
        $this->get(route('dashboard', ['search' => '100%']))->assertOk()->assertDontSee('Project 1</');
    }
}
