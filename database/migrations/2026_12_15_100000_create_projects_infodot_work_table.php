<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Actionable workflows W2: which project a process step in InfoDot became. The step's source is unique, so a step sent
 * twice makes one project; the project may go away while the row stays, so the step reads as cancelled, not unknown.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('projects_infodot_work', function (Blueprint $table) {
            $table->id();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->string('source', 120)->unique();
            $table->foreignId('project_id')->nullable()->constrained()->nullOnDelete();
            $table->string('link', 500)->nullable();
            $table->string('context', 255)->nullable();
            $table->timestamps();

            $table->index('project_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('projects_infodot_work');
    }
};
