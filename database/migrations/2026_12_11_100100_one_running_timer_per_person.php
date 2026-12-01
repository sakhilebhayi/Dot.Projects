<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * EA-8a (M6): a person has one clock running, but only the application said so. Two requests at once could start two.
 * A partial unique index (PostgreSQL and SQLite both support them) makes the database refuse the second.
 * Any person who already has more than one running keeps the newest; the older ones are stopped at zero minutes
 * so nothing is deleted.
 */
return new class extends Migration
{
    public function up(): void
    {
        $dupes = DB::table('time_entries')->whereNotNull('running_since')->groupBy('user_id')->havingRaw('count(*) > 1')->pluck('user_id');
        foreach ($dupes as $userId) {
            $keep = DB::table('time_entries')->where('user_id', $userId)->whereNotNull('running_since')->orderByDesc('running_since')->orderByDesc('id')->value('id');
            DB::table('time_entries')->where('user_id', $userId)->whereNotNull('running_since')->where('id', '!=', $keep)->update(['running_since' => null, 'minutes' => 0]);
        }
        if (! Schema::hasTable('time_entries')) {
            return;
        }
        DB::statement('CREATE UNIQUE INDEX IF NOT EXISTS time_entries_one_running_per_user ON time_entries (user_id) WHERE running_since IS NOT NULL');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS time_entries_one_running_per_user');
    }
};
