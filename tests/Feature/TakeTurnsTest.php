<?php

namespace Tests\Feature;

use App\Models\Project;
use App\Models\ProjectDecision;
use App\Models\ProjectGate;
use App\Models\ProjectIssue;
use App\Models\ProjectReport;
use App\Models\ProjectRisk;
use App\Models\Team;
use App\Models\User;
use App\Services\Gates;
use App\Services\Governance;
use App\Services\StatusReports;
use App\Support\TakeTurns;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use PDOException;
use Tests\TestCase;

/**
 * What happens to the second of two people in the same moment. The moment itself, with six processes, is tests/fixtures/together-race.php.
 */
class TakeTurnsTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = User::factory()->withPersonalTeam()->create();
        $team = Team::factory()->create(['user_id' => $this->owner->id, 'personal_team' => false]);
        $this->owner->forceFill(['current_team_id' => $team->id])->save();
        $this->actingAs($this->owner->fresh());
        $this->project = Project::create(['team_id' => $team->id, 'owner_id' => $this->owner->id, 'name' => 'Roof', 'status' => 'active']);
    }

    public function test_a_gate_read_before_somebody_else_decided_it_keeps_the_first_decision(): void
    {
        $gate = app(Gates::class)->add($this->project, $this->owner, ['title' => 'Ready'], null);
        $stale = ProjectGate::query()->findOrFail($gate->id);
        app(Gates::class)->decide($gate, $this->owner, 'held', 'Not safe yet');

        try {
            app(Gates::class)->decide($stale, $this->owner, 'conditional', 'Go ahead');
            $this->fail('The gate was decided twice.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('decided a moment ago', $e->getMessage());
        }

        $this->assertSame('held', $gate->fresh()->status);
        $this->assertSame(1, ProjectDecision::query()->where('project_id', $this->project->id)->count());
    }

    public function test_a_risk_that_happened_makes_one_issue(): void
    {
        $risk = app(Governance::class)->addRisk($this->project, $this->owner, ['title' => 'Rain', 'probability' => 2, 'impact' => 2]);
        $stale = ProjectRisk::query()->findOrFail($risk->id);
        app(Governance::class)->riskOccurred($risk, $this->owner);

        $this->assertThrows(fn () => app(Governance::class)->riskOccurred($stale, $this->owner), ValidationException::class);

        $this->assertSame(1, ProjectIssue::query()->where('project_id', $this->project->id)->count());
    }

    public function test_starting_a_report_again_opens_the_same_draft(): void
    {
        $first = app(StatusReports::class)->start($this->project, $this->owner);

        $this->assertTrue($first->is(app(StatusReports::class)->start($this->project, $this->owner)));
        $this->assertSame(1, ProjectReport::query()->where('project_id', $this->project->id)->count());
    }

    /** On a database of its own: inside another transaction, as every other test here is, nothing is tried again. */
    public function test_a_change_the_database_ends_starts_again_and_is_saved(): void
    {
        config(['database.connections.turns' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        $default = DB::getDefaultConnection();
        DB::setDefaultConnection('turns');

        try {
            Schema::create('things', function ($table) {
                $table->id();
                $table->string('name');
            });
            $thing = new class extends Model
            {
                protected $table = 'things';

                protected $guarded = [];

                public $timestamps = false;
            };
            $thing->fill(['name' => 'old'])->save();
            $tries = 0;

            TakeTurns::on($thing, function () use ($thing, &$tries) {
                $thing->update(['name' => 'new']);
                if (++$tries === 1) {
                    throw new QueryException('turns', 'update things', [], new PDOException('SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock; try restarting transaction'));
                }
            }, $thing);

            $this->assertSame(2, $tries);
            $this->assertSame('new', DB::table('things')->value('name'));
        } finally {
            DB::setDefaultConnection($default);
            DB::purge('turns');
        }
    }
}
