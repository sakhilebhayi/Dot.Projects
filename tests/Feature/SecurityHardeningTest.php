<?php

namespace Tests\Feature;

use App\Models\IntegrationDelivery;
use App\Models\Project;
use App\Models\TimeEntry;
use App\Models\User;
use App\Services\Integrations\Outbox;
use App\Services\ProjectTemplates;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/** EA-1 security and privacy fixes (S-02, S-05, S-08, D-04). */
class SecurityHardeningTest extends TestCase
{
    use RefreshDatabase;

    public function test_security_txt_names_a_contact_and_an_expiry(): void
    {
        $this->get('/.well-known/security.txt')->assertOk()
            ->assertHeader('Content-Type', 'text/plain; charset=UTF-8')
            ->assertSee('Contact: mailto:privacy@infodot.co.za')->assertSee('Expires: 2027-12-01');
    }

    public function test_the_time_export_writes_names_and_titles_as_text_not_formulas(): void
    {
        $owner = User::factory()->withPersonalTeam()->create(['name' => '=HYPERLINK("https://x")']);
        $this->actingAs($owner);
        $project = Project::create(['team_id' => $owner->currentTeam->id, 'owner_id' => $owner->id, 'name' => 'Plant', 'status' => 'active']);
        $task = $project->tasks()->create(['title' => '@SUM(A1)', 'status' => 'todo']);
        $entry = new TimeEntry(['project_id' => $project->id, 'task_id' => $task->id, 'work_date' => Carbon::today()->toDateString(), 'minutes' => 60, 'note' => "\tcmd"]);
        $entry->forceFill(['team_id' => $project->team_id, 'user_id' => $owner->id])->save();

        $csv = $this->get(route('projects.time.csv', $project))->assertOk()->streamedContent();

        $this->assertStringContainsString("'=HYPERLINK", $csv);
        $this->assertStringContainsString("'@SUM(A1)", $csv);
        $this->assertStringContainsString("'\tcmd", $csv);
    }

    public function test_only_the_owner_of_a_private_project_or_the_business_owner_can_share_it_as_a_template(): void
    {
        $boss = User::factory()->withPersonalTeam()->create();
        $team = $boss->currentTeam;
        $pm = User::factory()->create(['current_team_id' => $team->id]);
        $member = User::factory()->create(['current_team_id' => $team->id]);
        $team->users()->attach($pm, ['role' => 'admin']);
        $team->users()->attach($member, ['role' => 'admin']);
        $project = Project::withoutTeamScope(fn () => Project::create(['team_id' => $team->id, 'owner_id' => $pm->id, 'name' => 'Secret bid', 'status' => 'active', 'visibility' => 'private']));
        $project->members()->attach($member->id, ['role' => 'manager']);
        $templates = app(ProjectTemplates::class);

        $this->assertFalse($templates->canSave($member, $project->fresh()));
        $this->assertTrue($templates->canSave($pm, $project->fresh()));
        $this->assertTrue($templates->canSave($boss, $project->fresh()));
    }

    public function test_given_up_outbox_rows_are_pruned_after_ninety_days_and_pending_ones_never(): void
    {
        $team = User::factory()->withPersonalTeam()->create()->currentTeam;
        $row = fn (string $status, string $key, int $daysAgo) => tap(IntegrationDelivery::query()->forceCreate(['integration' => 'notify', 'team_id' => $team->id, 'event' => 'x', 'key' => $key, 'payload' => ['a' => 1], 'status' => $status, 'next_attempt_at' => now()]), fn ($d) => $d->forceFill(['updated_at' => now()->subDays($daysAgo)])->saveQuietly());
        $row('given_up', 'old', 91);
        $row('given_up', 'recent', 10);
        $row('pending', 'waiting', 200);

        app(Outbox::class)->prune();

        $this->assertSame(['recent', 'waiting'], IntegrationDelivery::query()->orderBy('key')->pluck('key')->all());
    }
}
