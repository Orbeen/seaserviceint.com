<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** What the Email finder learned about a domain, kept so the same server is not asked again for weeks. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('domain_finds', function (Blueprint $table) {
            $table->id();
            $table->string('domain', 190)->unique();
            $table->string('status', 20); // ok, catch_all, unknown
            $table->json('found');
            $table->string('reply', 255)->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('checked_at')->index();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('domain_finds');
    }
};
