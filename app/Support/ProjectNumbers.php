<?php

namespace App\Support;

use App\Models\Project;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * The next number of a project's register (R-01, CR-02, G-03...). Callers run inside a transaction.
 *
 * EA-7: the registers asked for `max(number) ... FOR UPDATE`, which PostgreSQL refuses ("FOR UPDATE is not allowed with
 * aggregate functions"), so adding a risk, issue, change, decision, gate, meeting, action or status report failed on
 * production while the SQLite tests passed. The project's own row is locked instead: two people adding to the same
 * register wait for each other and get consecutive numbers.
 */
final class ProjectNumbers
{
    /** @param  class-string<Model>  $model */
    public static function next(string $model, int $projectId): int
    {
        DB::table('projects')->where('id', $projectId)->lockForUpdate()->value('id');

        return (int) $model::query()->withoutGlobalScopes()->where('project_id', $projectId)->max('number') + 1;
    }
}
