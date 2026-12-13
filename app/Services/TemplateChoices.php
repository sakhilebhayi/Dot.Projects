<?php

namespace App\Services;

use App\Models\ProjectTemplate;
use App\Models\Team;
use App\Models\User;
use App\Support\StarterTemplates;
use Illuminate\Support\Collection;

/**
 * The templates offered on the New project screen and the Templates page (connected template library T5): the person's
 * recently used ones, the business's own and the starters, narrowed by a search. The template already chosen stays in
 * the list whatever the search, so a choice never disappears from under the person.
 */
class TemplateChoices
{
    public function __construct(private ProjectTemplates $templates, private TemplateUses $uses) {}

    /**
     * @param  string  $keep  the reference already chosen ("" for none), kept in the list whatever the search
     * @param  bool  $pullRecent  true: a recently used template is listed only under Recently used (the New project
     *                            screen's radio group, where one option must not appear twice); false: also in its own group
     * @return array{recent: list<array{ref: string, name: string, description: ?string, methodology: ?string, industry: ?string, structure: array<string, mixed>, model: ?ProjectTemplate}>, own: Collection<int, ProjectTemplate>, ownTotal: int, starters: Collection<array-key, Collection<string, array{name: string, industry: string, methodology: string, description: string, structure: array<string, mixed>}>>, matching: int}
     */
    public function for(Team $team, User $user, string $find = '', string $keep = '', bool $pullRecent = true): array
    {
        $find = mb_substr(trim($find), 0, 100);
        $recent = $find === '' ? $this->uses->recent($user, $team) : [];
        $skip = $pullRecent ? array_flip(array_column($recent, 'ref')) : [];
        $matching = count($recent);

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

        return ['recent' => $recent, 'own' => $own, 'ownTotal' => $all->count(), 'starters' => $starters, 'matching' => $matching];
    }
}
