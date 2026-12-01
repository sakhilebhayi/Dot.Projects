<?php

namespace App\Services\Integrations;

use App\Models\Project;
use App\Models\Team;
use App\Models\User;
use Illuminate\Notifications\Events\NotificationSent;
use Throwable;

/**
 * Every in-app notice Dot.Projects writes is also offered to Dot.Notify as an email event, the
 * way Dot.HR does it: listening to "a database notice was written" covers every place that tells
 * someone something. What goes out is the minimum: the business, the project, what kind of thing
 * happened (the notice's title) and a link back. The notice's own text, which can name people
 * and records, stays here. Whether an email is sent is the business's choice in Notify, event by
 * event. Nothing is sent when Notify is not set up, the business is not linked to InfoDot or the
 * person has no email; and nothing here can affect the notice itself.
 */
final class ForwardNoticesToNotify
{
    public function __construct(private NotifyClient $notify, private Outbox $outbox) {}

    public function handle(NotificationSent $event): void
    {
        if ($event->channel !== 'database' || ! $event->notifiable instanceof User || ! $this->notify->enabled()) {
            return;
        }
        try {
            $this->forward($event);
        } catch (Throwable $e) {
            report($e);
        }
    }

    private function forward(NotificationSent $event): void
    {
        /** @var User $recipient */
        $recipient = $event->notifiable;
        $id = (string) $event->notification->id;
        $notice = method_exists($event->notification, 'toDatabase') ? $event->notification->toDatabase($recipient) : [];
        $project = ! empty($notice['project_id']) ? Project::withoutTeamScope(fn () => Project::query()->find($notice['project_id'])) : null;
        // Business-level notices (timesheets) name their business instead of a project.
        $teamId = $project !== null ? $project->team_id : ($notice['team_id'] ?? null);
        $team = $teamId !== null ? Team::query()->find($teamId) : null;
        if ($id === '' || $team === null || ! filled($team->infodot_team_uuid) || ! filled($recipient->email) || ! $recipient->belongsToTeam($team) || ($project !== null && ! $project->canBeSeenBy($recipient))) {
            return;
        }
        $type = preg_replace('/[^a-z0-9_]/', '', strtolower((string) ($notice['type'] ?? 'update'))) ?: 'update';
        $name = 'projects.'.$type;
        $this->outbox->push('notify', $team->id, $name, $name.':'.$id.':'.sha1(strtolower(trim($recipient->email))), [
            'platform' => (string) config('services.notify.platform', 'projects'),
            'company_uuid' => (string) $team->infodot_team_uuid,
            'event' => $name,
            // Dot.Notify sends a notice outside its catalogue's "any" audience only to someone in the company; the
            // person's InfoDot uuid lets Notify confirm that with InfoDot even when they have never opened Notify.
            'recipient' => array_filter(['email' => $recipient->email, 'user_uuid' => $recipient->infodot_user_uuid ?: null]),
            'data' => [
                'business_name' => self::clean((string) $team->name),
                'project_name' => self::clean($project !== null ? (string) $project->name : 'Time and timesheets'),
                'title' => self::clean((string) ($notice['title'] ?? 'Update')),
                'url' => preg_replace('#^http://#i', 'https://', (string) ($notice['url'] ?? ($project !== null ? route('projects.show', $project) : route('time.index')))) ?? '',
            ],
            'idempotency_key' => $name.':'.$id,
        ]);
    }

    /** Names and titles go to another service: no control characters, at most 120 characters (EA-8, N-03). */
    public static function clean(string $text): string
    {
        $text = trim(preg_replace('/[\p{Cc}\p{Cf}]+/u', ' ', $text) ?? '');

        return mb_strimwidth($text, 0, 120, '…');
    }
}
