<?php

namespace Tests\Feature;

use App\Actions\Jetstream\RemoveTeamMember;
use App\Livewire\NotificationBell;
use App\Models\IntegrationDelivery;
use App\Models\Milestone;
use App\Models\Project;
use App\Models\User;
use App\Notifications\GovernanceNotification;
use App\Notifications\MilestoneDueSoonNotification;
use App\Services\Integrations\Outbox;
use App\Support\EssentialCron;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

/** EA-2: email and scheduler reliability (I-01..I-05, E-03..E-05). */
class CommunicationReliabilityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-02 09:00:00');
        Cache::flush();
    }

    /** @return array{boss: User, ed: User, kiln: Project} */
    private function business(): array
    {
        $boss = User::factory()->withPersonalTeam()->create(['name' => 'Bongi Boss']);
        $team = $boss->currentTeam;
        $team->forceFill(['infodot_team_uuid' => '7f3c2a10-1111-4222-8333-944455556666'])->save();
        $ed = User::factory()->create(['name' => 'Ed Editor', 'email' => 'ed@example.test', 'current_team_id' => $team->id]);
        $team->users()->attach($ed, ['role' => 'editor']);
        $kiln = Project::withoutTeamScope(fn () => Project::create(['team_id' => $team->id, 'owner_id' => $ed->id, 'name' => 'Kiln reline', 'status' => 'active']));

        return ['boss' => $boss, 'ed' => $ed, 'kiln' => $kiln];
    }

    private function notifyOn(): void
    {
        config(['services.notify.url' => 'https://notify.test/api/ingest/events', 'services.notify.secret' => 's', 'services.notify.platform' => 'projects']);
    }

    public function test_the_automation_sweep_and_the_outbox_run_under_essential_only_with_expiring_locks(): void
    {
        config(['dot_cron.essential_only' => true]);
        $events = collect(app(Schedule::class)->events());
        foreach (['automations:sweep', 'integrations:deliver', 'projects:check-milestones-due'] as $job) {
            $event = $events->first(fn ($e) => str_contains((string) $e->command, $job));
            $this->assertNotNull($event, $job.' is scheduled');
            $this->assertTrue(EssentialCron::isEssential($event), $job.' must keep running');
        }
        foreach ($events as $e) {
            if ($e->withoutOverlapping) {
                $this->assertLessThanOrEqual(60, $e->expiresAt, ($e->command ?? $e->description).' holds its lock too long');
            }
        }
    }

    public function test_without_notify_the_health_signals_say_email_is_off(): void
    {
        config(['services.notify.url' => null, 'services.notify.secret' => null]);
        $this->getJson('/ready')->assertJsonPath('checks.outbox.email_configured', false);
        $this->artisan('dot:cron-status')->expectsOutputToContain('email: OFF')->assertSuccessful();
        $this->notifyOn();
        $this->getJson('/ready')->assertJsonPath('checks.outbox.email_configured', true);
    }

    public function test_a_row_claimed_by_one_run_is_not_sent_by_another(): void
    {
        $this->notifyOn();
        ['ed' => $ed, 'kiln' => $kiln] = $this->business();
        Http::fake(['*' => Http::response(['ok' => true], 202)]);
        $ed->notify(new GovernanceNotification('risk_assigned', 'Risk given to you', 'x', $kiln->id, '/projects/'.$kiln->id));
        $row = IntegrationDelivery::query()->sole();
        // Another run has claimed it.
        IntegrationDelivery::query()->whereKey($row->id)->update(['next_attempt_at' => Carbon::now()->addMinutes(Outbox::CLAIM_MINUTES)]);

        $this->assertSame(0, app(Outbox::class)->deliver()['sent']);
        Http::assertNothingSent();
        Carbon::setTestNow(Carbon::now()->addMinutes(Outbox::CLAIM_MINUTES + 1));
        $this->assertSame(1, app(Outbox::class)->deliver()['sent']);
        Http::assertSentCount(1);
    }

    public function test_an_open_circuit_pauses_rows_without_using_their_attempts(): void
    {
        $this->notifyOn();
        ['ed' => $ed, 'kiln' => $kiln] = $this->business();
        Http::fake(['*' => Http::response('down', 503)]);
        foreach (range(1, 8) as $i) {
            $ed->notify(new GovernanceNotification('risk_assigned', 'Risk '.$i, 'x', $kiln->id, '/projects/'.$kiln->id));
        }

        app(Outbox::class)->deliver();

        $attempts = IntegrationDelivery::query()->orderBy('id')->pluck('attempts')->all();
        $this->assertContains(0, $attempts, 'rows skipped while the circuit was open keep every attempt');
        $this->assertSame(0, IntegrationDelivery::query()->where('status', 'given_up')->count());
    }

    public function test_timesheet_notices_reach_notify_with_their_business(): void
    {
        $this->notifyOn();
        ['ed' => $ed, 'kiln' => $kiln] = $this->business();
        $ed->notify(new GovernanceNotification('timesheet_approved', 'Timesheet approved', 'x', 0, route('time.index'), $kiln->team_id));

        $d = IntegrationDelivery::query()->sole();
        $this->assertSame('projects.timesheet_approved', $d->event);
        $this->assertSame('Time and timesheets', $d->payload['data']['project_name']);
    }

    public function test_people_who_left_get_no_reminders_and_their_projects_pass_to_the_owner(): void
    {
        ['boss' => $boss, 'ed' => $ed, 'kiln' => $kiln] = $this->business();
        $kiln->members()->attach($ed->id, ['role' => 'manager']);
        Milestone::query()->create(['project_id' => $kiln->id, 'title' => 'Refractory in', 'due_date' => Carbon::tomorrow()->toDateString(), 'status' => 'pending']);

        app(RemoveTeamMember::class)->remove($boss, $boss->currentTeam, $ed);
        $this->artisan('projects:check-milestones-due')->assertSuccessful();

        $this->assertSame(0, $ed->notifications()->count());
        $this->assertSame(1, $boss->notifications()->where('type', MilestoneDueSoonNotification::class)->count());
        $this->assertSame($boss->id, (int) Project::withoutTeamScope(fn () => $kiln->fresh())->owner_id);
        $this->assertDatabaseMissing('project_members', ['project_id' => $kiln->id, 'user_id' => $ed->id]);
    }

    public function test_the_bell_opens_a_notice_on_this_site_and_a_refresh_marks_nothing_read(): void
    {
        ['ed' => $ed, 'kiln' => $kiln] = $this->business();
        $ed->notify(new GovernanceNotification('risk_assigned', 'Risk given to you', 'x', $kiln->id, url('/projects/'.$kiln->id)));
        $ed->notify(new GovernanceNotification('risk_assigned', 'Elsewhere', 'x', $kiln->id, 'https://evil.test/phish'));
        [$own, $foreign] = [$ed->notifications()->where('data', 'like', '%Risk given%')->first(), $ed->notifications()->where('data', 'like', '%Elsewhere%')->first()];

        $bell = Livewire::actingAs($ed)->test(NotificationBell::class)->dispatch('notifications-refresh');
        $this->assertSame(2, $ed->unreadNotifications()->count());
        $bell->call('open', $own->id)->assertRedirect(url('/projects/'.$kiln->id));
        Livewire::actingAs($ed)->test(NotificationBell::class)->call('open', $foreign->id)->assertNoRedirect();
        $this->assertSame(0, $ed->unreadNotifications()->count());
    }
}
