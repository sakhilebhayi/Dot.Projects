<?php

namespace Tests\Feature;

use App\Livewire\NotificationBell;
use App\Models\Milestone;
use App\Models\Project;
use App\Models\User;
use App\Notifications\MilestoneDueSoonNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class NotificationBellTest extends TestCase
{
    use RefreshDatabase;

    public function test_dashboard_renders_notification_bell_for_authenticated_user(): void
    {
        $user = User::factory()->withPersonalTeam()->create();

        $this->actingAs($user)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSeeLivewire('notification-bell');
    }

    public function test_unread_count_reflects_database_notifications(): void
    {
        $owner = User::factory()->withPersonalTeam()->create();
        $project = Project::create([
            'team_id' => $owner->currentTeam->id,
            'owner_id' => $owner->id,
            'name' => 'Launch Readiness',
            'status' => 'active',
        ]);
        $milestone = Milestone::create([
            'project_id' => $project->id,
            'title' => 'Go-live',
            'due_date' => now()->addDay(),
            'status' => 'in_progress',
        ]);

        $owner->notify(new MilestoneDueSoonNotification($milestone));

        $this->assertDatabaseCount('notifications', 1);

        Livewire::actingAs($owner)
            ->test(NotificationBell::class)
            ->assertSet('loaded', false)
            ->assertDontSee('Milestone due soon')
            ->call('load')
            ->assertSet('loaded', true)
            ->assertSee('Milestone due soon');

        $this->assertEquals(1, $owner->fresh()->unreadNotifications()->count());
    }

    public function test_mark_all_as_read_clears_unread_count(): void
    {
        $owner = User::factory()->withPersonalTeam()->create();
        $project = Project::create([
            'team_id' => $owner->currentTeam->id,
            'owner_id' => $owner->id,
            'name' => 'Launch Readiness Two',
            'status' => 'active',
        ]);
        $milestone = Milestone::create([
            'project_id' => $project->id,
            'title' => 'Go-live',
            'due_date' => now()->addDay(),
            'status' => 'in_progress',
        ]);

        $owner->notify(new MilestoneDueSoonNotification($milestone));

        Livewire::actingAs($owner)
            ->test(NotificationBell::class)
            ->call('markAllAsRead');

        $this->assertEquals(0, $owner->fresh()->unreadNotifications()->count());
    }

    public function test_notifications_index_page_lists_notifications(): void
    {
        $owner = User::factory()->withPersonalTeam()->create();
        $project = Project::create([
            'team_id' => $owner->currentTeam->id,
            'owner_id' => $owner->id,
            'name' => 'Notify Index Project',
            'status' => 'active',
        ]);
        $milestone = Milestone::create([
            'project_id' => $project->id,
            'title' => 'Ship it',
            'due_date' => now()->addDay(),
            'status' => 'in_progress',
        ]);

        $owner->notify(new MilestoneDueSoonNotification($milestone));

        $this->actingAs($owner)
            ->get(route('notifications.index'))
            ->assertOk()
            ->assertSee('Milestone due soon');
    }

    /** EA-8 (U-03): the notifications page has the bell's "Mark all read", for the signed-in person only. */
    public function test_notifications_page_can_mark_all_read_for_the_signed_in_person_only(): void
    {
        $owner = User::factory()->withPersonalTeam()->create();
        $other = User::factory()->withPersonalTeam()->create();
        $project = Project::create(['team_id' => $owner->currentTeam->id, 'owner_id' => $owner->id, 'name' => 'Launch Readiness', 'status' => 'active']);
        $milestone = Milestone::create(['project_id' => $project->id, 'title' => 'Go-live', 'due_date' => now()->addDay(), 'status' => 'in_progress']);
        $owner->notify(new MilestoneDueSoonNotification($milestone));
        $other->notify(new MilestoneDueSoonNotification($milestone));

        $this->actingAs($owner)->get(route('notifications.index'))->assertOk()->assertSee('Mark all read');
        $this->assertStringNotContainsString('style=', (string) file_get_contents(resource_path('views/notifications/index.blade.php')), 'EA-8 U-02: no inline styles on the page');

        $this->actingAs($owner)->post(route('notifications.read-all'))->assertRedirect(route('notifications.index'));

        $this->assertSame(0, $owner->fresh()->unreadNotifications()->count());
        $this->assertSame(1, $other->fresh()->unreadNotifications()->count());
        $this->actingAs($owner)->get(route('notifications.index'))->assertDontSee('Mark all read');
    }
}
