<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Connected template library T5: which templates a person last started a project from, in which business, for the
 * "Recently used" group. One row per person, business and template ("starter:{key}" or "team:{id}"), moved forward on
 * each use. Written only when the person makes the project themselves, never by InfoDot's work receiver.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('project_template_uses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->string('ref', 60);
            $table->timestamp('used_at');
            $table->unique(['user_id', 'team_id', 'ref']);
            $table->index(['user_id', 'team_id', 'used_at']);
            $table->index('team_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('project_template_uses');
    }
};
