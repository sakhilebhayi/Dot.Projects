<?php

namespace Tests\Feature;

use App\Http\Controllers\Auth\EcosystemAuthController;
use App\Livewire\Projects\ProjectBoard;
use App\Livewire\Projects\TaskPanel;
use App\Models\AutomationApproval;
use App\Models\AutomationRun;
use App\Models\IntegrationDelivery;
use App\Models\Milestone;
use App\Models\Project;
use App\Models\ProjectComment;
use App\Models\ProjectStatus;
use App\Models\ProjectTask;
use App\Models\TimeEntry;
use App\Models\User;
use App\Notifications\GovernanceNotification;
use App\Notifications\MilestoneDueSoonNotification;
use App\Notifications\NewCommentNotification;
use App\Notifications\TaskAssignedNotification;
use App\Services\Automations;
use App\Services\Integrations\ForwardNoticesToNotify;
use App\Services\MembershipCleanup;
use App\Services\ProjectPeople;
use App\Services\ProjectStatuses;
use App\Services\ProjectWork;
use App\Services\Reporting;
use App\Services\TimeTracking;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Tests\TestCase;

/** EA-8b: closure, concurrency, notices and hardening. */
class FunctionSecurityEa8bTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-02 09:00:00');
    }

    /** @return array{boss: User, pm: User, ed: User, project: Project} */
    private function business(string $visibility = 'team'): array
    {
        $boss = User::factory()->withPersonalTeam()->create();
        $team = $boss->currentTeam;
        $make = function () use ($team) {
            $u = User::factory()->create(['current_team_id' => $team->id]);
            $team->users()->attach($u, ['role' => 'editor']);

            return $u;
        };
        $pm = $make();
        $ed = $make();
        $project = Project::create(['team_id' => $team->id, 'owner_id' => $pm->id, 'name' => 'Kiln', 'status' => 'active', 'visibility' => $visibility]);

        return ['boss' => $boss, 'pm' => $pm, 'ed' => $ed, 'project' => $project->fresh()];
    }

    // M1

    public function test_a_pending_closure_cannot_be_confirmed_after_work_is_reopened(): void
    {
        ['pm' => $pm, 'project' => $project] = $this->business();
        $m = $project->milestones()->create(['title' => 'Only', 'status' => 'completed']);
        $project->forceFill(['status' => 'pending_closure_approval'])->save();
        // The milestone is reopened by a path that does not go through syncStatusFromTasks.
        $m->forceFill(['status' => 'in_progress'])->save();

        $this->assertFalse($project->fresh()->confirmClosure());
        $this->assertSame('active', $project->fresh()->status);
    }

    public function test_reopening_a_task_withdraws_a_pending_closure(): void
    {
        ['pm' => $pm, 'project' => $project] = $this->business();
        $m = $project->milestones()->create(['title' => 'Only', 'status' => 'pending']);
        $task = $project->tasks()->create(['title' => 'T', 'status' => 'done', 'priority' => 'medium', 'milestone_id' => $m->id]);
        $m->syncStatusFromTasks();
        $project->refresh()->closeIfAllMilestonesCompleted();
        $this->assertSame('pending_closure_approval', $project->fresh()->status);

        $this->actingAs($pm);
        app(ProjectWork::class)->updateTask($task, ['status' => 'in_progress'], $pm);

        $this->assertSame('active', $project->fresh()->status);
    }

    public function test_a_milestone_whose_last_task_is_removed_is_no_longer_complete(): void
    {
        ['pm' => $pm, 'project' => $project] = $this->business();
        $m = $project->milestones()->create(['title' => 'Only', 'status' => 'pending']);
        $a = $project->tasks()->create(['title' => 'A', 'status' => 'done', 'priority' => 'medium', 'milestone_id' => $m->id]);
        $m->syncStatusFromTasks();
        $this->assertSame('completed', $m->fresh()->status);

        $a->delete();
        $m->fresh()->syncStatusFromTasks();

        $this->assertSame('pending', $m->fresh()->status);
    }

    public function test_deleting_the_last_incomplete_milestone_proposes_closure(): void
    {
        ['pm' => $pm, 'project' => $project] = $this->business();
        $project->milestones()->create(['title' => 'Done one', 'status' => 'completed']);
        $open = $project->milestones()->create(['title' => 'Open one', 'status' => 'in_progress']);

        $this->actingAs($pm);
        app(ProjectWork::class)->deleteMilestone($open);

        $this->assertSame('pending_closure_approval', $project->fresh()->status);
    }

    // M2

    public function test_saving_the_task_panel_sends_only_what_the_person_changed(): void
    {
        ['pm' => $pm, 'ed' => $ed, 'project' => $project] = $this->business();
        $task = $project->tasks()->create(['title' => 'Reline', 'status' => 'todo', 'priority' => 'medium']);

        $panel = Livewire::actingAs($pm)->test(TaskPanel::class, ['project' => $project, 'task' => $task]);
        // Someone else saves the priority and assignee while the panel is open.
        ProjectTask::query()->whereKey($task->id)->update(['priority' => 'urgent', 'assignee_id' => $ed->id]);
        $panel->set('title', 'Reline the kiln')->call('save')->assertHasNoErrors();

        $fresh = $task->fresh();
        $this->assertSame('Reline the kiln', $fresh->title);
        $this->assertSame('urgent', $fresh->priority);
        $this->assertSame($ed->id, $fresh->assignee_id);
    }

    // M7

    public function test_an_approval_answered_meanwhile_is_refused_and_the_run_is_not_carried_on_twice(): void
    {
        ['pm' => $pm, 'ed' => $ed, 'project' => $project] = $this->business();
        $this->actingAs($pm);
        $rule = app(Automations::class)->save(null, $pm->currentTeam, $pm, ['name' => 'R', 'project_id' => (string) $project->id, 'trigger' => 'task_status', 'param' => 'review', 'conditions' => [], 'actions' => [['type' => 'add_label', 'label' => 'Seen']]]);
        $run = (new AutomationRun)->forceFill(['team_id' => $project->team_id, 'rule_id' => $rule->id, 'project_id' => $project->id, 'subject_type' => 'task', 'subject_id' => 1, 'key' => 'k1', 'status' => 'awaiting', 'steps' => [['pending' => true]]]);
        $run->save();
        $mine = AutomationApproval::query()->create(['run_id' => $run->id, 'step' => 0, 'user_id' => $pm->id, 'status' => 'pending', 'expires_at' => now()->addDay()]);
        AutomationApproval::query()->create(['run_id' => $run->id, 'step' => 0, 'user_id' => $ed->id, 'status' => 'pending', 'expires_at' => now()->addDay()]);

        // The other person answers in the gap between this request reading the rows and updating them.
        $raced = false;
        DB::listen(function ($q) use (&$raced, $run) {
            if (! $raced && str_starts_with($q->sql, 'select') && str_contains($q->sql, 'automation_approvals')) {
                $raced = true;
                DB::table('automation_approvals')->where('run_id', $run->id)->update(['status' => 'approved']);
            }
        });
        $before = $run->fresh()->steps;

        try {
            app(Automations::class)->decide($mine, $pm, true, null);
            $this->fail('expected a refusal');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('already been answered', $e->errors()['approval'][0]);
        }
        $this->assertSame($before, $run->fresh()->steps, 'the run was not carried on by the loser');
    }

    // M8

    public function test_tasks_made_by_a_rule_start_in_the_projects_first_status(): void
    {
        ['pm' => $pm, 'project' => $project] = $this->business();
        $initial = app(ProjectStatuses::class)->initial($project);
        $this->assertNotSame('todo', $initial['status']);
        $this->actingAs($pm);
        $svc = app(Automations::class);
        $rule = $svc->save(null, $pm->currentTeam, $pm, ['name' => 'Make', 'project_id' => (string) $project->id, 'trigger' => 'task_status', 'param' => 'review', 'conditions' => [], 'actions' => [['type' => 'create_tasks', 'titles' => 'Follow up', 'due_days' => '', 'assign' => 'none', 'priority' => 'medium']]]);
        $svc->setActive($rule, $pm, true);
        $trigger = $project->tasks()->create(['title' => 'Trigger', 'status' => 'backlog', 'priority' => 'medium']);
        app(ProjectWork::class)->updateTask($trigger, ['status' => 'review'], $pm);

        $made = ProjectTask::query()->where('title', 'Follow up')->first();
        $this->assertNotNull($made);
        $this->assertSame($initial['status'], $made->status);
        $this->assertSame($initial['status_id'], $made->status_id);
    }

    // N-01

    public function test_a_person_removed_from_a_private_project_is_told_nothing_and_holds_no_work(): void
    {
        ['pm' => $pm, 'ed' => $ed, 'project' => $project] = $this->business('private');
        $this->actingAs($pm);
        app(ProjectPeople::class)->add($project, $pm, $ed->id, 'member');
        $task = $project->tasks()->create(['title' => 'Reline', 'status' => 'todo', 'priority' => 'medium', 'assignee_id' => $ed->id]);
        $this->actingAs($pm);
        app(ProjectPeople::class)->remove($project, $ed->id);

        $this->assertNull($task->fresh()->assignee_id);
        Notification::fake();
        $this->assertFalse($project->fresh()->tell($ed, new GovernanceNotification('x', 'T', 'M', $project->id, '/')));
        $this->assertTrue($project->fresh()->tell($pm, new GovernanceNotification('x', 'T', 'M', $project->id, '/')));
        Notification::assertSentToTimes($pm, GovernanceNotification::class, 1);
        Notification::assertNotSentTo($ed, GovernanceNotification::class);
    }

    public function test_comments_and_assignments_do_not_reach_someone_who_lost_access(): void
    {
        ['pm' => $pm, 'ed' => $ed, 'project' => $project] = $this->business('private');
        $task = $project->tasks()->create(['title' => 'Reline', 'status' => 'todo', 'priority' => 'medium', 'assignee_id' => $ed->id]);
        Notification::fake();

        $this->actingAs($pm);
        $this->assertFalse($project->tell($ed, new TaskAssignedNotification($task)));
        $this->assertFalse($project->tell($ed, new NewCommentNotification(new ProjectComment, $project, $task)));
        Notification::assertNothingSent();
    }

    public function test_leaving_the_business_clears_open_assignments(): void
    {
        ['boss' => $boss, 'ed' => $ed, 'project' => $project] = $this->business();
        $open = $project->tasks()->create(['title' => 'Open', 'status' => 'todo', 'priority' => 'medium', 'assignee_id' => $ed->id]);
        $done = $project->tasks()->create(['title' => 'Done', 'status' => 'done', 'priority' => 'medium', 'assignee_id' => $ed->id]);

        MembershipCleanup::left($boss->currentTeam, $ed);

        $this->assertNull($open->fresh()->assignee_id);
        $this->assertSame($ed->id, $done->fresh()->assignee_id);
    }

    public function test_notify_forwarding_skips_someone_who_cannot_see_the_project(): void
    {
        config(['services.notify.url' => 'https://notify.test/api/ingest/events', 'services.notify.secret' => 'test-secret-for-notify', 'services.notify.platform' => 'projects']);
        Http::fake();
        ['pm' => $pm, 'ed' => $ed, 'project' => $project] = $this->business('private');
        $project->team->forceFill(['infodot_team_uuid' => '7f3c2a10-1111-4222-8333-944455556666'])->save();
        $ed->forceFill(['email' => 'ed@example.test'])->save();
        $pm->forceFill(['email' => 'pm@example.test'])->save();

        // A direct notify() that slipped past a call site: the forwarder is the last gate.
        $ed->notify(new GovernanceNotification('x', 'T', 'M', $project->id, 'http://localhost/p'));
        $this->assertSame(0, IntegrationDelivery::query()->count());
        $pm->notify(new GovernanceNotification('x', 'T', 'M', $project->id, 'http://localhost/p'));
        $this->assertSame(1, IntegrationDelivery::query()->count());
    }

    // N-02

    public function test_a_milestone_reminder_is_sent_once_a_day_and_again_the_next_day(): void
    {
        ['pm' => $pm, 'project' => $project] = $this->business();
        Milestone::create(['project_id' => $project->id, 'title' => 'Beta', 'due_date' => now()->addDay(), 'status' => 'in_progress']);

        $this->artisan('projects:check-milestones-due')->assertExitCode(0);
        $this->artisan('projects:check-milestones-due')->assertExitCode(0);
        $this->assertSame(1, $pm->notifications()->where('type', MilestoneDueSoonNotification::class)->count());

        // Late in the evening and early next morning are different days, though under 24 hours apart.
        Carbon::setTestNow('2026-11-02 23:50:00');
        $this->artisan('projects:check-milestones-due');
        $this->assertSame(1, $pm->notifications()->where('type', MilestoneDueSoonNotification::class)->count());
        Carbon::setTestNow('2026-11-03 00:10:00');
        $this->artisan('projects:check-milestones-due');
        $this->assertSame(2, $pm->notifications()->where('type', MilestoneDueSoonNotification::class)->count());
    }

    // N-03

    public function test_text_sent_to_notify_is_capped_and_stripped_of_control_characters(): void
    {
        $clean = ForwardNoticesToNotify::clean("Bad\x00title\x1b[31m\n".str_repeat('x', 300));
        $this->assertLessThanOrEqual(120, mb_strlen($clean));
        $this->assertDoesNotMatchRegularExpression('/[\x00-\x1f]/', $clean);
    }

    public function test_the_notifications_page_does_not_link_to_a_foreign_address(): void
    {
        ['pm' => $pm] = $this->business();
        $pm->notify(new class extends \Illuminate\Notifications\Notification
        {
            public function via($n): array
            {
                return ['database'];
            }

            public function toDatabase($n): array
            {
                return ['title' => 'Evil', 'message' => 'm', 'url' => 'https://evil.example/phish'];
            }
        });

        $this->actingAs($pm)->get(route('notifications.index'))->assertOk()->assertDontSee('evil.example');
    }

    // S-2

    public function test_a_headerless_post_from_the_same_site_is_not_accepted(): void
    {
        $m = new \ReflectionMethod(EcosystemAuthController::class, 'postedFromInfoDot');
        $c = app(EcosystemAuthController::class);
        $same = Request::create('/x', 'POST', [], [], [], ['HTTP_SEC_FETCH_SITE' => 'same-site']);
        $origin = Request::create('/x', 'POST', [], [], [], ['HTTP_SEC_FETCH_SITE' => 'same-origin']);
        $this->assertFalse($m->invoke($c, $same));
        $this->assertTrue($m->invoke($c, $origin));
    }

    // S-3

    public function test_a_client_cannot_rewrite_the_project_held_by_a_component(): void
    {
        ['pm' => $pm, 'ed' => $ed, 'project' => $project] = $this->business();

        $this->expectException(CannotUpdateLockedPropertyException::class);
        Livewire::actingAs($pm)->test(ProjectBoard::class, ['project' => $project])
            ->set('project.owner_id', $ed->id);
    }

    // S-7

    public function test_a_report_export_with_array_parameters_is_not_a_server_error(): void
    {
        ['pm' => $pm] = $this->business();
        $type = array_key_first(Reporting::REPORTS);
        $r = $this->actingAs($pm)->get(route('reporting.export', ['format' => 'csv', 'type' => $type, 'sort' => ['x'], 'filters' => ['from' => ['a'], 'projects' => [['b']], 'period' => ['c']], 'columns' => [['d']]]));
        $this->assertLessThan(500, $r->getStatusCode());
    }

    // S-8

    public function test_moving_or_assigning_a_task_of_another_project_is_a_plain_404(): void
    {
        ['pm' => $pm, 'project' => $project] = $this->business();
        ['project' => $foreign] = $this->business();
        $theirs = $foreign->tasks()->create(['title' => 'Theirs', 'status' => 'todo', 'priority' => 'medium']);

        foreach ([['moveTask', 'done'], ['assignTask', $pm->id]] as [$method, $arg]) {
            try {
                Livewire::actingAs($pm)->test(ProjectBoard::class, ['project' => $project])->call($method, $theirs->id, $arg);
                $this->fail($method.' should not find a task of another project');
            } catch (ModelNotFoundException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    // S-5

    public function test_csp_reports_with_invented_directives_are_ignored_and_keys_are_hashed(): void
    {
        Cache::flush();
        $body = ['csp-report' => ['effective-directive' => str_repeat('a', 5000), 'blocked-uri' => 'https://x.example/y']];
        $this->postJson('/csp-report', $body)->assertNoContent();
        $this->postJson('/csp-report', ['csp-report' => ['effective-directive' => 'script-src-elem', 'blocked-uri' => 'https://x.example/y']])->assertNoContent();
        $this->assertTrue(Cache::has('csp:'.sha1('script-src-elem:x.example').':'.now()->format('Y-m-d')));
    }

    // M9

    public function test_removing_a_status_moves_its_tasks_in_bulk_and_syncs_milestones_once(): void
    {
        ['pm' => $pm, 'project' => $project] = $this->business();
        $svc = app(ProjectStatuses::class);
        $this->actingAs($pm);
        $svc->customise($project, $pm);
        $project->unsetRelation('statuses');
        $statuses = $svc->for($project);
        $from = $statuses->firstWhere('category', 'review');
        $to = $statuses->firstWhere('category', 'done');
        $m = $project->milestones()->create(['title' => 'M', 'status' => 'pending']);
        $project->tasks()->create(['title' => 'A', 'status' => 'review', 'status_id' => $from['id'], 'priority' => 'medium', 'milestone_id' => $m->id]);
        $project->tasks()->create(['title' => 'B', 'status' => 'review', 'status_id' => $from['id'], 'priority' => 'medium', 'milestone_id' => $m->id]);

        $svc->remove(ProjectStatus::query()->findOrFail($from['id']), $pm, $to['key']);

        $this->assertSame(2, $project->tasks()->where('status', 'done')->whereNotNull('completed_at')->count());
        $this->assertSame('completed', $m->fresh()->status);
        $this->assertSame('pending_closure_approval', $project->fresh()->status);
    }

    // L12

    public function test_redoing_a_task_on_the_board_restamps_its_completion(): void
    {
        ['pm' => $pm, 'project' => $project] = $this->business();
        $task = $project->tasks()->create(['title' => 'T', 'status' => 'in_progress', 'priority' => 'medium']);
        $board = Livewire::actingAs($pm)->test(ProjectBoard::class, ['project' => $project]);
        $board->call('moveTask', $task->id, 'done');
        $this->assertNotNull($task->fresh()->completed_at);
        $board->call('moveTask', $task->id, 'in_progress');
        $this->assertNull($task->fresh()->completed_at);
        Carbon::setTestNow('2026-11-05 09:00:00');
        $board->call('moveTask', $task->id, 'done');
        $this->assertSame('2026-11-05 09:00:00', $task->fresh()->completed_at->toDateTimeString());
    }

    // L8

    public function test_stopping_a_timer_keeps_the_day_within_24_hours(): void
    {
        ['pm' => $pm, 'project' => $project] = $this->business();
        $this->actingAs($pm);
        $svc = app(TimeTracking::class);
        $svc->start($pm, $project, null, null, false);
        (new TimeEntry(['project_id' => $project->id, 'work_date' => Carbon::today(), 'minutes' => 23 * 60, 'billable' => false]))->forceFill(['team_id' => $project->team_id, 'user_id' => $pm->id])->save();
        Carbon::setTestNow(now()->addHours(5));

        $stopped = $svc->stop($pm);

        $this->assertSame(60, $stopped->minutes);
    }
}
