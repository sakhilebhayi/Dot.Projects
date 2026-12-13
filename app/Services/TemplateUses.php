<?php

namespace App\Services;

use App\Models\ProjectTemplate;
use App\Models\Team;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * "Recently used" (connected template library T5): the templates a person last started a project from, per business.
 * Read back through ProjectTemplates::find, so a template the business removed, or one from another business, drops out.
 */
class TemplateUses
{
    public const SHOWN = 4;

    public function __construct(private ProjectTemplates $templates) {}

    public function record(User $user, Team $team, string $ref): void
    {
        if ($this->templates->find($team, $ref) === null) {
            return;
        }

        DB::table('project_template_uses')->upsert(
            [['user_id' => $user->id, 'team_id' => $team->id, 'ref' => $ref, 'used_at' => now()]],
            ['user_id', 'team_id', 'ref'],
            ['used_at'],
        );
    }

    /** @return list<array{ref: string, name: string, description: ?string, methodology: ?string, industry: ?string, structure: array<string, mixed>, model: ?ProjectTemplate}> most recent first */
    public function recent(User $user, Team $team): array
    {
        $found = [];
        $refs = DB::table('project_template_uses')->where('user_id', $user->id)->where('team_id', $team->id)
            ->orderByDesc('used_at')->orderByDesc('id')->limit(self::SHOWN * 3)->pluck('ref');

        foreach ($refs as $ref) {
            if (count($found) === self::SHOWN) {
                break;
            }
            if ($template = $this->templates->find($team, (string) $ref)) {
                $found[] = $template;
            }
        }

        return $found;
    }
}
