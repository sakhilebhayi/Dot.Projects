<?php

namespace App\Services;

use App\Models\Project;
use App\Models\Team;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Labour cost: time in approved weeks, at each person's hourly rate in force on the day worked.
 * Rates are dated, per person per business, and seen and set only by the business owner and
 * admins. Hours from someone without a rate are counted as unpriced, never priced by guesswork.
 */
final class LabourCost
{
    /** @return array<int, list<array{from: string, cents: int}>> user id => rates, newest first */
    public function rates(Team $team): array
    {
        return DB::table('person_rates')->where('team_id', $team->id)->orderByDesc('effective_from')->get()
            ->groupBy('user_id')->map(fn (Collection $g) => $g->map(fn ($r) => ['from' => Carbon::parse($r->effective_from)->toDateString(), 'cents' => (int) $r->hourly_cents])->values()->all())->all();
    }

    public function setRate(Team $team, User $by, int $userId, ?int $cents, ?string $from): void
    {
        if (! Workload::oversees($by, $team)) {
            throw ValidationException::withMessages(['rate' => 'Only the business owner or an admin sets rates.']);
        }
        if ($team->allUsers()->firstWhere('id', $userId) === null) {
            throw ValidationException::withMessages(['rate' => 'Choose someone in this business.']);
        }
        if ($cents === null || $cents < 0 || $cents > 10_000_000) {
            throw ValidationException::withMessages(['rate' => 'Give the hourly rate in rand, up to R 100 000.']);
        }
        try {
            $date = Carbon::parse((string) $from)->toDateString();
        } catch (\Throwable) {
            throw ValidationException::withMessages(['rate' => 'Give the date the rate applies from.']);
        }
        ProjectFacts::bumpTeam((int) $team->id);
        DB::table('person_rates')->updateOrInsert(['team_id' => $team->id, 'user_id' => $userId, 'effective_from' => $date], ['hourly_cents' => $cents, 'set_by' => $by->id, 'updated_at' => Carbon::now(), 'created_at' => Carbon::now()]);
    }

    /** @param array<int, list<array{from: string, cents: int}>> $rates */
    public static function rateOn(array $rates, int $userId, Carbon $day): ?int
    {
        foreach ($rates[$userId] ?? [] as $r) {
            if ($r['from'] <= $day->toDateString()) {
                return $r['cents'];
            }
        }

        return null;
    }

    /**
     * The project's labour cost to date from approved time.
     *
     * @return array{cents: int, minutes: int, unpriced: int, people: list<array{name: string, minutes: int, cents: int, unpriced: int}>}
     */
    public function forProject(Project $project): array
    {
        $rates = $this->rates($project->team);
        // Aggregated in the database (EA-8a, M5): one row per person, day and entry length with how many entries share
        // it. The rounding is per entry, round(minutes * rate / 60), so it is applied to one entry of each row and
        // multiplied by the count; that gives exactly what summing entry by entry gave.
        $rows = DB::table('time_entries')->where('project_id', $project->id)->whereNull('running_since')
            ->whereDate('work_date', '>=', '2000-01-01')->whereDate('work_date', '<=', Carbon::today()->toDateString())
            ->groupBy('user_id', 'work_date', 'minutes')->selectRaw('user_id, work_date, minutes, count(*) as n')->orderBy('work_date')->orderBy('user_id')->get();
        if ($rows->isNotEmpty()) {
            $approvedBy = DB::table('timesheets')->where('team_id', $project->team_id)->where('status', 'approved')->whereIn('user_id', $rows->pluck('user_id')->unique()->values())->get(['user_id', 'week_start'])
                ->map(fn ($t) => $t->user_id.'|'.Carbon::parse($t->week_start)->toDateString())->flip();
            $rows = $rows->filter(fn ($r) => $approvedBy->has($r->user_id.'|'.TimeTracking::weekStart(Carbon::parse($r->work_date))->toDateString()))->values();
        }
        $names = $rows->isEmpty() ? collect() : DB::table('users')->whereIn('id', $rows->pluck('user_id')->unique()->values())->pluck('name', 'id');
        $people = [];
        $cents = 0;
        $unpriced = 0;
        $total = 0;
        foreach ($rows as $r) {
            $minutes = (int) $r->minutes * (int) $r->n;
            $rate = self::rateOn($rates, (int) $r->user_id, Carbon::parse($r->work_date));
            $p = &$people[$r->user_id];
            $p ??= ['name' => (string) ($names[$r->user_id] ?? ''), 'minutes' => 0, 'cents' => 0, 'unpriced' => 0];
            $p['minutes'] += $minutes;
            $total += $minutes;
            if ($rate === null) {
                $p['unpriced'] += $minutes;
                $unpriced += $minutes;
            } else {
                $c = (int) round((int) $r->minutes * $rate / 60) * (int) $r->n;
                $p['cents'] += $c;
                $cents += $c;
            }
            unset($p);
        }
        usort($people, fn ($a, $b) => $b['minutes'] <=> $a['minutes']);

        return ['cents' => $cents, 'minutes' => $total, 'unpriced' => $unpriced, 'people' => $people];
    }
}
