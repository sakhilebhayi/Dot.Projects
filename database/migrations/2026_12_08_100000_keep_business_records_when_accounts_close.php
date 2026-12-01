<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * EA-1 (D-01): closing an account must never delete a business's records. These user foreign keys
 * cascaded, so deleting a person deleted the projects they owned (with every task, risk, cost and
 * baseline in them), their time, timesheets, comments and approval rows. They now restrict: the
 * account-closing action hands projects over and anonymises the person instead of deleting them.
 */
return new class extends Migration
{
    /** @var array<string, string> */
    private array $keys = [
        'projects' => 'owner_id',
        'time_entries' => 'user_id',
        'timesheets' => 'user_id',
        'project_comments' => 'user_id',
        'automation_approvals' => 'user_id',
    ];

    public function up(): void
    {
        foreach ($this->keys as $table => $column) {
            Schema::table($table, function (Blueprint $t) use ($column) {
                $t->dropForeign([$column]);
                $t->foreign($column)->references('id')->on('users')->restrictOnDelete();
            });
        }
    }

    public function down(): void
    {
        foreach ($this->keys as $table => $column) {
            Schema::table($table, function (Blueprint $t) use ($column) {
                $t->dropForeign([$column]);
                $t->foreign($column)->references('id')->on('users')->cascadeOnDelete();
            });
        }
    }
};
