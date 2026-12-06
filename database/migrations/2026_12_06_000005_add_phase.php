<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Two campaigns: Phase 1 writes to the people behind vessels coming to Bangladesh,
 * Phase 2 asks shipping companies abroad to quote or list us as their agent.
 * Each lead belongs to one; Phase 2 has its own three emails.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('leads', function (Blueprint $table) {
            $table->unsignedTinyInteger('phase')->default(1)->index()->after('source');
        });
        // Leads found by keyword search (Analyzer) are the agent campaign; everything else was written for vessels.
        DB::table('leads')->where('source', 'search')->update(['phase' => 2]);

        Schema::table('sequence_steps', function (Blueprint $table) {
            $table->unsignedTinyInteger('phase')->default(1)->after('id');
            // Starts with department_id, so its foreign key keeps an index when the old one goes.
            $table->unique(['department_id', 'phase', 'position']);
        });
        Schema::table('sequence_steps', function (Blueprint $table) {
            $table->dropUnique(['department_id', 'position']);
        });
        foreach ([1 => 0, 2 => 3, 3 => 7] as $position => $days) {
            DB::table('sequence_steps')->insert(['phase' => 2, 'position' => $position, 'day_offset' => $days, 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        DB::table('sequence_steps')->where('phase', 2)->delete();
        Schema::table('sequence_steps', function (Blueprint $table) {
            $table->unique(['department_id', 'position']);
        });
        Schema::table('sequence_steps', function (Blueprint $table) {
            $table->dropUnique(['department_id', 'phase', 'position']);
            $table->dropColumn('phase');
        });
        Schema::table('leads', function (Blueprint $table) {
            $table->dropIndex(['phase']);
            $table->dropColumn('phase');
        });
    }
};
