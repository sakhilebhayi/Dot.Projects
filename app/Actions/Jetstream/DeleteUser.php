<?php

namespace App\Actions\Jetstream;

use App\Models\IntegrationDelivery;
use App\Models\Project;
use App\Models\Team;
use App\Models\User;
use App\Services\Activity;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Jetstream\Contracts\DeletesTeams;
use Laravel\Jetstream\Contracts\DeletesUsers;

/**
 * Closes a person's account without taking any business's records with it (EA-1, D-01).
 *
 * - Businesses the person owns are deleted, as before: that is their own data.
 * - Projects they own in someone else's business pass to that business's owner, and the change is logged.
 * - If they still left work behind elsewhere (time, timesheets, comments, approvals), the account is
 *   anonymised instead of deleted, so that work and its cost history stay whole. Name, email, password,
 *   photo, two-factor secrets, the InfoDot link, sessions, tokens, notices and queued emails are removed.
 * - Otherwise the row is deleted.
 *
 * The database backs this up: the user foreign keys on those business records restrict deletion.
 */
class DeleteUser implements DeletesUsers
{
    /** Business records that must outlive the person who made them (their user foreign keys restrict deletion). */
    public const KEPT_RECORDS = [
        'projects' => 'owner_id',
        'time_entries' => 'user_id',
        'timesheets' => 'user_id',
        'project_comments' => 'user_id',
        'automation_approvals' => 'user_id',
    ];

    public function __construct(protected DeletesTeams $deletesTeams) {}

    public function delete(User $user): void
    {
        DB::transaction(function () use ($user) {
            $this->deleteTeams($user);
            $this->handOverProjects($user);
            $this->forgetQueuedEmails($user);
            $user->deleteProfilePhoto();
            $user->tokens->each->delete();
            $user->notifications()->delete();
            DB::table(config('session.table', 'sessions'))->where('user_id', $user->id)->delete();

            if ($this->leftWorkBehind($user)) {
                $this->anonymise($user);
            } else {
                $user->delete();
            }
        });
    }

    /** Delete the teams and team associations attached to the user. */
    protected function deleteTeams(User $user): void
    {
        $user->teams()->detach();

        $user->ownedTeams->each(function (Team $team) {
            $this->deletesTeams->delete($team);
        });
    }

    /** Projects the person owns in other businesses pass to each business's owner. */
    protected function handOverProjects(User $user): void
    {
        Project::withoutTeamScope(fn () => Project::query()->where('owner_id', $user->id)->with('team')->get())
            ->each(function (Project $project) use ($user) {
                $to = $project->team?->user_id;
                if ($to === null || (int) $to === (int) $user->id) {
                    return;
                }
                Project::withoutTeamScope(function () use ($project, $user, $to) {
                    $project->forceFill(['owner_id' => $to])->save();
                    Activity::record('project.owner_handed_over', $project, ['owner_id' => ['from' => $user->id, 'to' => (int) $to], 'reason' => 'account_closed']);
                });
            });
    }

    /** Emails still waiting in the outbox for this person are dropped; they would go to a closed account. */
    protected function forgetQueuedEmails(User $user): void
    {
        $hash = sha1(strtolower(trim((string) $user->email)));
        IntegrationDelivery::query()->where('integration', 'notify')->where('status', '!=', 'sent')
            ->where('key', 'like', '%:'.$hash)->delete();
    }

    protected function leftWorkBehind(User $user): bool
    {
        // Audit lines in other businesses keep their author too ("Former member"), so the account is kept anonymised.
        foreach (self::KEPT_RECORDS + ['activities' => 'user_id'] as $table => $column) {
            if (DB::table($table)->where($column, $user->id)->exists()) {
                return true;
            }
        }

        return false;
    }

    protected function anonymise(User $user): void
    {
        $user->forceFill([
            'name' => 'Former member',
            'email' => 'closed-'.$user->id.'-'.Str::lower(Str::random(12)).'@accounts.invalid',
            'email_verified_at' => null,
            'password' => bcrypt(Str::random(64)),
            'remember_token' => null,
            'current_team_id' => null,
            'profile_photo_path' => null,
            'two_factor_secret' => null,
            'two_factor_recovery_codes' => null,
            'two_factor_confirmed_at' => null,
            'infodot_user_uuid' => null,
        ])->save();
    }
}
