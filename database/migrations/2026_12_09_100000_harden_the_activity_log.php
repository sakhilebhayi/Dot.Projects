<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * EA-3 (A-02): the activity log keeps who set off a rule's action, and a project's history is no longer erased with
 * the project: its lines stay with the business (project_id becomes empty, the subject keeps its id).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('activities', function (Blueprint $table) {
            $table->foreignId('triggered_by')->nullable()->after('user_id')->constrained('users')->nullOnDelete();
        });
        Schema::table('activities', function (Blueprint $table) {
            $table->dropForeign(['project_id']);
            $table->foreign('project_id')->references('id')->on('projects')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('activities', function (Blueprint $table) {
            $table->dropForeign(['project_id']);
            $table->foreign('project_id')->references('id')->on('projects')->cascadeOnDelete();
        });
        Schema::table('activities', function (Blueprint $table) {
            $table->dropConstrainedForeignId('triggered_by');
        });
    }
};
