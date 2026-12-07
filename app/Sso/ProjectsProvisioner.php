<?php

namespace App\Sso;

use App\Actions\Ecosystem\FollowInfoDotContext;
use App\Actions\Ecosystem\ProvisionUserFromInfoDot;
use App\Mail\SsoClaimCodeMail;
use App\Models\User;
use Dot\Connect\Exceptions\ConnectUnavailable;
use Dot\SsoClient\Contracts\UserProvisioner;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * What the shared sign-in package needs to know about Projects' users table. Matching rules and the claim flow live in the
 * package; this class only reads and writes users. It never touches a password, two-factor settings or tokens, and it
 * touches team memberships only when Dot Connect is switched on (R-81), through the same sync the older sign-in uses.
 */
class ProjectsProvisioner implements UserProvisioner
{
    public function findByUuid(string $uuid): ?Authenticatable
    {
        return User::query()->where('infodot_user_uuid', $uuid)->first();
    }

    public function findByEmail(string $email): ?Authenticatable
    {
        return User::query()->whereRaw('lower(email) = ?', [mb_strtolower(trim($email))])->first();
    }

    public function uuidOf(Authenticatable $user): ?string
    {
        return $user instanceof User ? $user->infodot_user_uuid : null;
    }

    public function hasVerifiedEmail(Authenticatable $user): bool
    {
        return $user instanceof User && $user->email_verified_at !== null;
    }

    public function link(Authenticatable $user, string $uuid): void
    {
        $user->forceFill(['infodot_user_uuid' => $uuid])->save();
    }

    public function confirmEmail(Authenticatable $user): void
    {
        if ($user instanceof User && $user->email_verified_at === null) {
            $user->forceFill(['email_verified_at' => now()])->save();
        }
    }

    public function create(array $claims): ?Authenticatable
    {
        return app(ProvisionUserFromInfoDot::class)->create($claims['email'], $claims['name'], $claims['sub']);
    }

    public function afterSignIn(Authenticatable $user, array $claims): void
    {
        // Company teams are not in the OIDC token, and the personal workspace is made at creation. R-81: with Connect on,
        // the person's companies are read from InfoDot now, and they open in the business they are working in. With
        // Connect off this reads nothing. If InfoDot cannot be asked they land as before, and the next page asks again.
        if ($user instanceof User) {
            try {
                app(FollowInfoDotContext::class)($user, atSignIn: true);
                $user->unsetRelation('currentTeam');
            } catch (ConnectUnavailable $e) {
                Log::warning('Dot Connect: the business context could not be read at sign-in.', ['reason' => $e->reason]);
            }
        }
    }

    public function sendClaimCode(Authenticatable $user, string $code, int $minutes): void
    {
        if ($user instanceof User) {
            Mail::to($user->email)->send(new SsoClaimCodeMail($user->name, $code, $minutes));
        }
    }
}
