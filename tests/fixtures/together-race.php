<?php

/*
 * Six processes change the same project, day, week or register at the same moment. Everybody gets an answer they can understand, nothing happens
 * twice, no limit is passed and nothing is lost. The test suite cannot show this: it has one connection. It commits rows: never for a real database.
 */

use App\Models\BudgetLine;
use App\Models\Milestone;
use App\Models\Project;
use App\Models\ProjectGate;
use App\Models\ProjectRisk;
use App\Models\ProjectTask;
use App\Models\Team;
use App\Models\User;
use App\Services\CostLedger;
use App\Services\Gates;
use App\Services\Governance;
use App\Services\InfoDot\ProjectsWorkReceiver;
use App\Services\ProjectStatuses;
use App\Services\ProjectWork;
use App\Services\StatusReports;
use App\Services\TimeTracking;
use Dot\Connect\Jwt\Pass;
use Dot\Connect\Work\WorkOrder;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Process\Process;

require __DIR__.'/../../vendor/autoload.php';
(require __DIR__.'/../../bootstrap/app.php')->make(Kernel::class)->bootstrap();
// Laravel shows an error it was not expecting and then ends with success: here that has to count as a failure.
set_exception_handler(function (Throwable $e): void {
    fwrite(STDERR, 'FAIL '.$e::class.': '.$e->getMessage().' at '.$e->getFile().':'.$e->getLine()."\n");
    exit(1);
});
app()->isProduction() && exit('never in production');
// SQLite then lets one writer in at a time and the others wait, so the script can be tried without a server.
config(['database.connections.sqlite.transaction_mode' => 'IMMEDIATE', 'database.connections.sqlite.busy_timeout' => 20000]);

if (isset($argv[1])) {
    $n = (int) $argv[2];
    $id = json_decode($argv[4], true);
    $owner = User::findOrFail($id['owner']);
    Auth::setUser($owner);
    $project = Project::findOrFail($id['project']);
    $task = fn (int $which): ProjectTask => ProjectTask::findOrFail($id['tasks'][$which % 6]);
    $given = match ($argv[1]) {
        'finish', 'label', 'wait' => [$task($n), $task($n + 1)],
        'gate' => ProjectGate::findOrFail($id['gate']),
        'happened' => ProjectRisk::findOrFail($id['risk']),
        'budget' => BudgetLine::findOrFail($id['line']),
        'order' => Milestone::findOrFail($id['milestones'][$n]),
        default => null,
    };
    $run = match ($argv[1]) {
        'risk' => fn () => app(Governance::class)->addRisk($project, $owner, ['title' => "Risk {$n}", 'probability' => 2, 'impact' => 2]),
        'add' => fn () => app(ProjectWork::class)->addTask($project, "New {$n}", $id['milestone']),
        'finish' => fn () => app(ProjectWork::class)->updateTask($given[0], ['status' => 'done'], $owner),
        'label' => fn () => app(ProjectWork::class)->addLabel($given[0], 'Urgent'),
        'wait' => fn () => app(ProjectWork::class)->addDependency($given[0], $given[1], $owner),
        'order' => fn () => app(ProjectWork::class)->moveMilestone($given, $n % 2 ? 'up' : 'down'),
        'own' => fn () => app(ProjectStatuses::class)->customise($project, $owner),
        'report' => fn () => app(StatusReports::class)->start($project, $owner),
        'gate' => fn () => app(Gates::class)->decide($given, $owner, 'conditional', 'Finish the rest'),
        'happened' => fn () => app(Governance::class)->riskOccurred($given, $owner),
        'budget' => fn () => app(CostLedger::class)->revise($given, $owner, 100_00 * ($n + 2), "Change {$n}", null),
        'clock' => fn () => app(TimeTracking::class)->start($owner, $project, null, null, false),
        'log' => fn () => app(TimeTracking::class)->log($owner, $project, ['work_date' => Carbon::yesterday()->toDateString(), 'minutes' => 300]),
        'week' => fn () => app(TimeTracking::class)->sheet($owner, $owner->currentTeam, Carbon::today()),
        'step' => fn () => app(ProjectsWorkReceiver::class)->create(new WorkOrder("step:race-{$project->id}", (string) $owner->currentTeam->infodot_team_uuid, (string) $owner->infodot_user_uuid, 'Step', null, null, null, ['One', 'Two'], null, 'Race'),
            new Pass('infodot', Pass::SERVICE, ['work'], null, null, null, null, 'race', time() + 60)),
    };
    DB::connection()->getPdo();
    while (microtime(true) < (float) $argv[3]) {
        usleep(200);
    }
    try {
        $run();
        echo 'fine';
    } catch (ValidationException) {
        echo 'refused';
    }
    exit(0);
}

/** @return array<string, int> what the six said */
function six(string $what, array $ids): array
{
    $start = sprintf('%.4F', microtime(true) + 1.2);
    $all = array_map(fn (int $n): Process => new Process([PHP_BINARY, __FILE__, $what, (string) $n, $start, json_encode($ids)],
        env: ['APP_ENV' => 'testing', 'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array', 'BROADCAST_CONNECTION' => 'null', 'QUEUE_CONNECTION' => 'sync', 'MAIL_MAILER' => 'array'], timeout: 60), range(0, 5));
    array_walk($all, fn (Process $p) => $p->start());
    array_walk($all, fn (Process $p) => $p->wait());

    return array_count_values(array_map(fn (Process $p): string => $p->isSuccessful() ? $p->getOutput() : 'ERROR '.trim(preg_replace('/\s+/', ' ', mb_substr($p->getOutput().$p->getErrorOutput(), 0, 400))), $all));
}

$bad = 0;
$say = function (string $what, int $round, bool $ok, array $said, string $found, array $want = ['fine' => 6]) use (&$bad): void {
    ksort($said);
    $ok = $ok && $said === $want;
    $bad += $ok ? 0 : 1;
    echo $ok ? 'ok   ' : 'FAIL ', "round {$round}, {$what}: {$found}; ", json_encode($said), "\n";
};

for ($round = 1; $round <= 2; $round++) {
    $owner = User::factory()->withPersonalTeam()->create(['email' => 'race-'.str()->uuid().'@example.test']);
    $team = Team::query()->forceCreate(['user_id' => $owner->id, 'name' => 'Race', 'personal_team' => false, 'infodot_team_uuid' => (string) str()->uuid()]);
    $owner->forceFill(['current_team_id' => $team->id, 'infodot_user_uuid' => (string) str()->uuid()])->save();
    Auth::setUser($owner->fresh());
    $project = Project::create(['team_id' => $team->id, 'owner_id' => $owner->id, 'name' => 'Race', 'status' => 'active']);
    $milestones = array_map(fn (int $m): int => Milestone::create(['project_id' => $project->id, 'title' => "Stage {$m}", 'status' => 'pending', 'sort_order' => $m])->id, range(0, 5));
    $tasks = array_map(fn (int $t): int => ProjectTask::create(['project_id' => $project->id, 'milestone_id' => $milestones[0], 'title' => "Task {$t}", 'status' => 'todo', 'priority' => 'medium', 'sort_order' => $t])->id, range(0, 5));
    $risk = app(Governance::class)->addRisk($project, $owner, ['title' => 'It may rain', 'probability' => 2, 'impact' => 2]);
    $gate = app(Gates::class)->add($project, $owner, ['title' => 'Ready'], null);
    $line = app(CostLedger::class)->addLine($project, $owner, 'labour', 'Crew', 100_00, null);
    $ids = ['owner' => $owner->id, 'project' => $project->id, 'milestone' => $milestones[1], 'milestones' => $milestones, 'tasks' => $tasks, 'risk' => $risk->id, 'gate' => $gate->id, 'line' => $line->id];
    $of = fn (string $table) => DB::table($table)->where('project_id', $project->id);

    $said = six('risk', $ids);
    $found = $of('project_risks')->orderBy('number')->pluck('number')->map(fn ($x) => (int) $x)->all();
    $say('six risks', $round, $found === range(1, 7), $said, 'numbers '.implode(' ', $found));

    $said = six('happened', $ids);
    $found = $of('project_issues')->count();
    $say('one risk happened, said six times', $round, $found === 1, $said, "{$found} issue", ['fine' => 1, 'refused' => 5]);

    $said = six('label', $ids);
    $found = [$of('project_labels')->count(), DB::table('project_label_task')->whereIn('project_task_id', $tasks)->count()];
    $say('one new label on six tasks', $round, $found === [1, 6], $said, "{$found[0]} label on {$found[1]} tasks");

    $said = six('wait', $ids);
    $found = DB::table('task_dependencies')->whereIn('successor_id', $tasks)->count();
    $say('six tasks waiting in a ring', $round, $found === 5, $said, "{$found} waits", ['fine' => 5, 'refused' => 1]);
    DB::table('task_dependencies')->whereIn('successor_id', $tasks)->delete();

    $said = six('order', $ids);
    $found = $of('milestones')->orderBy('sort_order')->pluck('sort_order')->map(fn ($x) => (int) $x)->all();
    $say('six milestones moved', $round, $found === range(0, 5), $said, 'places '.implode(' ', $found));

    $said = six('finish', $ids);
    $found = [DB::table('milestones')->where('id', $milestones[0])->value('status'), DB::table('projects')->where('id', $project->id)->value('status')];
    $say('the last six tasks finished', $round, $found === ['completed', 'pending_closure_approval'], $said, 'stage '.$found[0].', project '.$found[1]);

    $said = six('add', $ids);
    $found = $of('project_tasks')->where('status', 'backlog')->distinct()->count('sort_order');
    $say('six new tasks', $round, $found === 6, $said, "{$found} places");

    $said = six('own', $ids);
    $found = $of('project_statuses')->count();
    $say('own statuses made six times', $round, $found === 5, $said, "{$found} statuses");

    $said = six('report', $ids);
    $found = $of('project_reports')->count();
    $say('a status report started six times', $round, $found === 1, $said, "{$found} draft");

    $said = six('gate', $ids);
    $found = $of('project_decisions')->count();
    $say('a gate decided six times', $round, $found === 1, $said, "{$found} decision", ['fine' => 1, 'refused' => 5]);

    $said = six('budget', $ids);
    $steps = DB::table('budget_revisions')->where('budget_line_id', $line->id)->orderBy('id')->get();
    $joined = $steps->every(fn ($r, $i) => (int) $r->from_cents === ($i === 0 ? 0 : (int) $steps[$i - 1]->to_cents)) && (int) $steps->last()->to_cents === (int) DB::table('budget_lines')->where('id', $line->id)->value('budget_cents');
    $say('six changes to one budget line', $round, $joined && $steps->count() === 7, $said, $steps->count().' steps, '.($joined ? 'joined up' : 'with gaps'));

    $said = six('clock', $ids);
    $found = DB::table('time_entries')->where('user_id', $owner->id)->whereNotNull('running_since')->count();
    $say('one person starts the clock six times', $round, $found === 1, $said, "{$found} running");

    $said = six('log', $ids);
    $found = (int) DB::table('time_entries')->where('user_id', $owner->id)->whereDate('work_date', Carbon::yesterday()->toDateString())->sum('minutes');
    $say('six times five hours on one day', $round, $found === 1200, $said, ($found / 60).' hours', ['fine' => 4, 'refused' => 2]);

    $said = six('week', $ids);
    $found = DB::table('timesheets')->where('user_id', $owner->id)->count();
    $say('one week opened six times', $round, $found === 1, $said, "{$found} week");

    $said = six('step', $ids);
    $found = DB::table('projects')->where('team_id', $team->id)->count() - 1;
    $say('one step from InfoDot sent six times', $round, $found === 1, $said, "{$found} project");
}
exit($bad === 0 ? 0 : 1);
