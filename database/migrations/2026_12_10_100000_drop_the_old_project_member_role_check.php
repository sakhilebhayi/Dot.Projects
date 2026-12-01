<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * EA-7: project_members.role was created as an enum, which on PostgreSQL is a CHECK constraint (owner, manager, member).
 * R-34 P6a widened the column to a string for the viewer role but, unlike 2026_08_09 for projects.status, never dropped
 * that constraint, so adding a project viewer failed on PostgreSQL (production). SQLite rebuilt the table, so tests
 * passed. The roles are validated by the app (Project::ROLES).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE project_members DROP CONSTRAINT IF EXISTS project_members_role_check');
        }
    }

    public function down(): void
    {
        // Not restored: it would refuse the viewer role the app relies on.
    }
};
