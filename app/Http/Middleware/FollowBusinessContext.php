<?php

namespace App\Http\Middleware;

use App\Actions\Ecosystem\FollowInfoDotContext;
use App\Models\Team;
use App\Models\User;
use Closure;
use Dot\Connect\Exceptions\ConnectUnavailable;
use Dot\Connect\Support\Connect;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * R-81: while a person works here, their companies, roles and access follow InfoDot within about a minute, instead of
 * only at sign-in.
 *
 * Does nothing unless DOTCONNECT_ENABLED is on, someone is signed in and their account is linked to InfoDot. It sits
 * in the web group just before the company check (EnsureCompanyEntitled), so a person removed from a company is in a
 * workspace they still have by the time that asks, and Livewire's endpoints are covered too.
 *
 * When InfoDot cannot be reached the request carries on with what is already known here: Dot.Projects is not one of
 * the platforms that close when the answer is unknown (R-81 decision 4 names Finance, HR and Files). A person InfoDot
 * has suspended is signed out.
 */
class FollowBusinessContext
{
    public function __construct(private FollowInfoDotContext $follow) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! Connect::enabled() || ! $user instanceof User || blank($user->infodot_user_uuid)) {
            return $next($request);
        }

        try {
            $outcome = ($this->follow)($user);
        } catch (ConnectUnavailable $e) {
            Log::info('Dot Connect: the business context could not be read; carrying on with what is known here.', ['reason' => $e->reason]);

            return $next($request);
        }

        if ($outcome === FollowInfoDotContext::ENDED) {
            return $this->signOut($request);
        }

        // The person may have just lost the company they were working in: they carry on in their own workspace.
        $user->unsetRelation('currentTeam');

        if ($user->current_team_id === null) {
            $personal = $user->ownedTeams()->where('personal_team', true)->first();

            if ($personal instanceof Team) {
                $user->switchTeam($personal);
            }
        }

        return $next($request);
    }

    private function signOut(Request $request): Response
    {
        Auth::guard('web')->logout();

        if ($request->hasSession()) {
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }

        if ($request->expectsJson() || $request->headers->has('X-Livewire')) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        return redirect()->route('login');
    }
}
