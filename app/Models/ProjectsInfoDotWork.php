<?php

namespace App\Models;

use App\Services\InfoDot\ProjectsWorkReceiver;
use Dot\Connect\Work\WorkUpdates;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A step of a business process in InfoDot that is done here as a project (work contract 0.4.2): the source names the
 * step and the project is the one made for it. Read only by the work receiver and the project's settings notice, both of
 * which filter by team or project themselves.
 *
 * @property int $id
 * @property int $team_id
 * @property string $source
 * @property int|null $project_id
 * @property string|null $link
 * @property string|null $context
 * @property Carbon|null $created_at
 * @property-read Project|null $project
 */
class ProjectsInfoDotWork extends Model
{
    protected $table = 'projects_infodot_work';

    protected $guarded = ['id'];

    /**
     * Where InfoDot explains this step: only a step InfoDot sent, on the site its own link leads to. InfoDot decides there who
     * may read it; nothing about the work goes along.
     */
    public function stepHelpUrl(): ?string
    {
        if (preg_match('/^infodot:process-step:([0-9a-f-]{36})$/', (string) $this->source, $step) !== 1) {
            return null;
        }

        $site = parse_url((string) $this->link);

        return is_array($site) && ($site['scheme'] ?? null) === 'https' && isset($site['host']) ? 'https://'.$site['host'].'/steps/'.$step[1].'/help' : null;
    }

    /**
     * Tell InfoDot where the step behind this project stands, straight after the response. The rows are found now,
     * because a deleted project's rows lose their project_id. A failure is left for InfoDot's own check.
     */
    public static function reportFor(int $projectId): void
    {
        $ids = self::where('project_id', $projectId)->pluck('id')->all();

        if ($ids === []) {
            return;
        }

        dispatch(function () use ($ids) {
            self::whereKey($ids)->get()
                ->each(fn (self $work) => app(WorkUpdates::class)->tryReport($work->source, ProjectsWorkReceiver::receipt($work)));
        })->afterResponse();
    }

    /** @return BelongsTo<Project, $this> */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }
}
