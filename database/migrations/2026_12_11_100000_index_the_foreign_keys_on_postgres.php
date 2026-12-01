<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * EA-8a (H1): PostgreSQL does not index foreign-key columns by itself (SQLite and the tests never showed it), so
 * every "tasks of this project", "projects of this business" and cascade delete scanned the table. Built
 * CONCURRENTLY so a live site is never locked; IF NOT EXISTS makes a re-run safe. Columns already covered by the
 * leading column of a composite index (time_entries.project_id, project_members.project_id and so on) are left out.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    /** @var array<string, array{0: string, 1: string}> index name => [table, column] */
    public const INDEXES = [
        'project_tasks_project_id_idx' => ['project_tasks', 'project_id'],
        'project_tasks_milestone_id_idx' => ['project_tasks', 'milestone_id'],
        'project_tasks_assignee_id_idx' => ['project_tasks', 'assignee_id'],
        'project_tasks_parent_id_idx' => ['project_tasks', 'parent_id'],
        'milestones_project_id_idx' => ['milestones', 'project_id'],
        'projects_team_id_idx' => ['projects', 'team_id'],
        'projects_owner_id_idx' => ['projects', 'owner_id'],
        'budget_lines_project_id_idx' => ['budget_lines', 'project_id'],
        'budget_revisions_budget_line_id_idx' => ['budget_revisions', 'budget_line_id'],
        'cost_items_budget_line_id_idx' => ['cost_items', 'budget_line_id'],
        'project_members_user_id_idx' => ['project_members', 'user_id'],
    ];

    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }
        foreach (self::INDEXES as $name => [$table, $column]) {
            DB::statement("CREATE INDEX CONCURRENTLY IF NOT EXISTS {$name} ON {$table} ({$column})");
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }
        foreach (array_keys(self::INDEXES) as $name) {
            DB::statement("DROP INDEX CONCURRENTLY IF EXISTS {$name}");
        }
    }
};
