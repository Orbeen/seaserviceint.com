<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * One row per search of a keyword (as in the backlink tool): searching a keyword again after it finished
 * is a new row with its own date, results and website breakdown, never merged with the earlier one.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('keyword_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('keyword_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete(); // who pressed Search
            $table->string('status', 20)->default('pending')->index(); // pending, searching, done, error
            $table->string('control', 20)->nullable(); // paused, stop
            $table->timestamp('control_at')->nullable();
            $table->string('control_by', 100)->nullable();
            $table->string('control_note', 190)->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('searched_at')->nullable();
            $table->unsignedInteger('duration_seconds')->nullable();
            $table->unsignedInteger('results_count')->nullable();
            $table->unsignedInteger('added_count')->nullable();
            $table->json('ingest_report')->nullable();
            $table->string('last_error', 1000)->nullable();
            $table->timestamps();
        });
        Schema::table('keywords', function (Blueprint $table) {
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete(); // who added it; with created_at it makes the batch
        });
        Schema::table('sites', function (Blueprint $table) {
            $table->foreignId('keyword_run_id')->nullable()->constrained()->nullOnDelete();
        });

        // Each existing keyword becomes its own first run, with the same id: the extension may still post
        // results to /keywords/runs/{id}/results for a search that started before this change.
        foreach (DB::table('keywords')->orderBy('id')->get() as $k) {
            DB::table('keyword_runs')->insert([
                'id' => $k->id, 'keyword_id' => $k->id, 'status' => $k->status, 'control' => $k->control, 'control_at' => $k->control_at,
                'searched_at' => $k->searched_at, 'results_count' => $k->results_count, 'added_count' => $k->added_count,
                'last_error' => $k->last_error, 'created_at' => $k->created_at, 'updated_at' => $k->updated_at,
            ]);
        }
        DB::table('sites')->whereNotNull('keyword_id')->update(['keyword_run_id' => DB::raw('keyword_id')]);

        Schema::table('keywords', function (Blueprint $table) {
            $table->dropIndex(['status']);
            $table->dropColumn(['status', 'control', 'control_at', 'searched_at', 'results_count', 'added_count', 'last_error']);
        });
    }

    public function down(): void
    {
        Schema::table('keywords', function (Blueprint $table) {
            $table->string('status', 20)->default('pending')->index();
            $table->string('control', 20)->nullable();
            $table->timestamp('control_at')->nullable();
            $table->timestamp('searched_at')->nullable();
            $table->unsignedInteger('results_count')->nullable();
            $table->unsignedInteger('added_count')->nullable();
            $table->string('last_error', 1000)->nullable();
        });
        // Back to one row per keyword: each keyword keeps its newest search.
        foreach (DB::table('keyword_runs')->whereIn('id', DB::table('keyword_runs')->selectRaw('max(id)')->groupBy('keyword_id'))->get() as $r) {
            DB::table('keywords')->where('id', $r->keyword_id)->update([
                'status' => $r->status, 'control' => $r->control, 'control_at' => $r->control_at, 'searched_at' => $r->searched_at,
                'results_count' => $r->results_count, 'added_count' => $r->added_count, 'last_error' => $r->last_error,
            ]);
        }
        Schema::table('sites', function (Blueprint $table) {
            $table->dropConstrainedForeignId('keyword_run_id');
        });
        Schema::table('keywords', function (Blueprint $table) {
            $table->dropConstrainedForeignId('user_id');
        });
        Schema::dropIfExists('keyword_runs');
    }
};
