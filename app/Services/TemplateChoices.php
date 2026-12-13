<?php

namespace App\Services;

use App\Models\ProjectTemplate;
use App\Models\Team;
use App\Models\User;
use App\Services\InfoDot\CompanyJourney;
use App\Support\StarterTemplates;
use Illuminate\Support\Collection;

/**
 * The templates offered on the New project screen and the Templates page (connected template library T5): the person's
 * recently used ones, the business's own and the starters, narrowed by a search. The template already chosen stays in
 * the list whatever the search, so a choice never disappears from under the person.
 */
class TemplateChoices
{
    public function __construct(private ProjectTemplates $templates, private TemplateUses $uses, private CompanyJourney $journey) {}

    /**
     * @param  string  $keep  the reference already chosen ("" for none), kept in the list whatever the search
     * @param  bool  $pullRecent  true: a recently used template is listed only under Recently used (the New project
     *                            screen's radio group, where one option must not appear twice); false: also in its own group
     * @return array{forYou: array{company: string, stage: string, stage_name: string, level: int|null, level_name: string|null, about: string, templates: list<array{ref: string, name: string, description: ?string, methodology: ?string, industry: ?string, structure: array<string, mixed>, model: ?ProjectTemplate}>}|null, recent: list<array{ref: string, name: string, description: ?string, methodology: ?string, industry: ?string, structure: array<string, mixed>, model: ?ProjectTemplate}>, own: Collection<int, ProjectTemplate>, ownTotal: int, starters: Collection<array-key, Collection<string, array{name: string, industry: string, methodology: string, description: string, stages: list<string>, structure: array<string, mixed>}>>, matching: int}
     */
    public function for(Team $team, User $user, string $find = '', string $keep = '', bool $pullRecent = true): array
    {
        $find = mb_substr(trim($find), 0, 100);
        $forYou = $find === '' ? $this->forYou($user, $team) : null;
        $shownFirst = $forYou === null ? [] : array_flip(array_column($forYou['templates'], 'ref'));
        $recent = $find === '' ? $this->uses->recent($user, $team) : [];
        if ($pullRecent) {
            $recent = array_values(array_filter($recent, fn (array $t): bool => ! isset($shownFirst[$t['ref']])));
        }
        $skip = $pullRecent ? $shownFirst + array_flip(array_column($recent, 'ref')) : [];
        $matching = count($recent) + count($shownFirst);

        $all = $this->templates->forTeam($team);
        $own = $all->filter(function (ProjectTemplate $t) use ($find, $keep, $skip, &$matching): bool {
            $ref = 'team:'.$t->id;
            if (isset($skip[$ref])) {
                return false;
            }
            $hit = ProjectTemplates::matches([$t->name, $t->description], $find);
            $matching += (int) $hit;

            return $hit || $ref === $keep;
        })->values();

        $starters = collect(StarterTemplates::all())->filter(function (array $t, string $key) use ($find, $keep, $skip, &$matching): bool {
            $ref = 'starter:'.$key;
            if (isset($skip[$ref])) {
                return false;
            }
            $hit = ProjectTemplates::matches([$t['name'], $t['description'], StarterTemplates::INDUSTRIES[$t['industry']] ?? null], $find);
            $matching += (int) $hit;

            return $hit || $ref === $keep;
        })->groupBy('industry', true);

        return ['forYou' => $forYou, 'recent' => $recent, 'own' => $own, 'ownTotal' => $all->count(), 'starters' => $starters, 'matching' => $matching];
    }

    /**
     * "For your business": the starters for the business's InfoDot journey stage, and why. Null when the stage is not
     * known (Connect off, a personal team, an account or business not linked, InfoDot out of reach).
     *
     * @return array{company: string, stage: string, stage_name: string, level: int|null, level_name: string|null, about: string, templates: list<array{ref: string, name: string, description: ?string, methodology: ?string, industry: ?string, structure: array<string, mixed>, model: ?ProjectTemplate}>}|null
     */
    private function forYou(User $user, Team $team): ?array
    {
        $journey = $this->journey->for($user, $team);
        if ($journey === null) {
            return null;
        }
        $templates = array_values(array_filter(array_map(
            fn (string $key) => $this->templates->find($team, 'starter:'.$key),
            StarterTemplates::forStage($journey['stage']),
        )));

        return $templates === [] ? null : $journey + [
            'company' => (string) $team->name,
            'about' => CompanyJourney::STAGES[$journey['stage']],
            'templates' => $templates,
        ];
    }
}
