<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Keywords searched through the Chrome extension, the websites they find, and where a lead came from. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('keywords', function (Blueprint $table) {
            $table->id();
            $table->string('keyword', 191)->unique();
            $table->string('language', 2)->nullable();
            $table->string('country', 2)->nullable();
            $table->unsignedSmallInteger('max_pages')->nullable();
            $table->boolean('map_search')->default(false);
            $table->boolean('urgent')->default(false);
            $table->string('status', 20)->default('pending')->index(); // pending, searching, done, error
            $table->string('control', 20)->nullable(); // paused, stop
            $table->timestamp('control_at')->nullable();
            $table->timestamp('searched_at')->nullable();
            $table->unsignedInteger('results_count')->nullable();
            $table->unsignedInteger('added_count')->nullable();
            $table->string('last_error', 1000)->nullable();
            $table->timestamps();
        });
        Schema::create('sites', function (Blueprint $table) {
            $table->id();
            $table->string('domain', 191)->unique();
            $table->foreignId('keyword_id')->nullable()->constrained()->nullOnDelete();
            $table->string('status', 20)->default('pending')->index(); // pending, kept, rejected, no_email, failed, added, dismissed
            $table->string('email')->nullable();
            $table->string('snippet_email', 500)->nullable(); // seen by the extension on Google
            $table->string('phone', 500)->nullable();
            $table->string('matched_words', 500)->nullable();
            $table->string('note', 500)->nullable();
            $table->timestamp('checked_at')->nullable();
            $table->timestamps();
        });
        Schema::create('settings', function (Blueprint $table) {
            $table->string('key', 50)->primary();
            $table->text('value')->nullable();
        });
        Schema::table('leads', function (Blueprint $table) {
            $table->string('source', 10)->default('manual')->index(); // manual, or search (sent after the manual ones)
        });
    }

    public function down(): void
    {
        Schema::table('leads', function (Blueprint $table) {
            $table->dropIndex(['source']);
            $table->dropColumn('source');
        });
        Schema::dropIfExists('settings');
        Schema::dropIfExists('sites');
        Schema::dropIfExists('keywords');
    }
};
