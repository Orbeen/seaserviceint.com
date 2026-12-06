<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** What the checker finds beside the email, a company name a person can correct, and who found the site (Analyzer KPI). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sites', function (Blueprint $table) {
            $table->string('company', 150)->nullable();
            $table->string('facebook', 500)->nullable();
            $table->string('linkedin', 500)->nullable();
            $table->string('youtube', 500)->nullable();
            $table->string('contact_form', 500)->nullable(); // the contact form's page, or "Yes"
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->index('created_at');
        });
        // Sites found by a search belong to whoever pressed Search.
        foreach (DB::table('keyword_runs')->whereNotNull('user_id')->get(['id', 'user_id']) as $run) {
            DB::table('sites')->where('keyword_run_id', $run->id)->update(['user_id' => $run->user_id]);
        }
    }

    public function down(): void
    {
        Schema::table('sites', function (Blueprint $table) {
            $table->dropIndex(['created_at']);
            $table->dropConstrainedForeignId('user_id');
            $table->dropColumn(['company', 'facebook', 'linkedin', 'youtube', 'contact_form']);
        });
    }
};
