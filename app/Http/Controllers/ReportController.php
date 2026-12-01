<?php

namespace App\Http\Controllers;

use App\Models\SavedReport;
use App\Models\Team;
use App\Models\User;
use App\Services\Activity;
use App\Services\ReportExport;
use App\Services\Reporting;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Report files: a report as set on the Reports page, or a saved one, as CSV, Excel or PDF. Each
 * is worked out for the person downloading it, so a shared report never hands over more than
 * that person may see.
 */
class ReportController extends Controller
{
    public function export(Request $request, string $format, Reporting $reporting, ReportExport $export): Response
    {
        abort_unless(isset(ReportExport::FORMATS[$format]), 404);
        $type = (string) $request->query('type');
        // Query strings can carry arrays where a value is expected (sort[]=x, filters[from][]=x): only strings reach the report.
        $filters = array_filter((array) $request->query('filters', []), fn ($v, $k) => $k === 'projects' ? is_array($v) : is_string($v), ARRAY_FILTER_USE_BOTH);
        if (isset($filters['projects'])) {
            $filters['projects'] = array_values(array_filter($filters['projects'], 'is_string'));
        }
        $sort = $request->query('sort');
        try {
            $config = Reporting::normalise($type, [
                'filters' => $filters,
                'columns' => array_values(array_filter((array) $request->query('columns', []), 'is_string')) ?: null,
                'sort' => is_string($sort) ? $sort : null,
                'desc' => $request->boolean('desc'),
            ]);
        } catch (ValidationException) {
            abort(404);
        }
        [$team, $me] = $this->who($request);
        Activity::recordTeam('report.exported', $team, ['report' => $type, 'format' => $format]);

        return $export->download($format, $type, null, $config, $reporting->run($type, $team, $me, $config), $team, $me);
    }

    public function saved(Request $request, SavedReport $saved, string $format, Reporting $reporting, ReportExport $export): Response
    {
        abort_unless(isset(ReportExport::FORMATS[$format]), 404);
        [$team, $me] = $this->who($request);
        abort_unless($saved->team_id === $team->id && $saved->readableBy($me), 404);
        $config = Reporting::normalise($saved->type, $saved->config);
        Activity::recordTeam('report.exported', $team, ['report' => $saved->type, 'format' => $format, 'saved_report_id' => $saved->id], $saved);

        return $export->download($format, $saved->type, $saved->name, $config, $reporting->run($saved->type, $team, $me, $config), $team, $me);
    }

    /** @return array{0: Team, 1: User} */
    private function who(Request $request): array
    {
        /** @var User $me */
        $me = $request->user();
        /** @var Team|null $team */
        $team = $me->currentTeam;
        abort_if($team === null, 404);

        return [$team, $me];
    }
}
