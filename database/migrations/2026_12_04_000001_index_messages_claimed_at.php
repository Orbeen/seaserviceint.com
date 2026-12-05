<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The sender counts today's emails and reads the last send time per mailbox before every email. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('messages', fn (Blueprint $table) => $table->index(['mailbox_id', 'claimed_at']));
    }

    public function down(): void
    {
        Schema::table('messages', fn (Blueprint $table) => $table->dropIndex(['mailbox_id', 'claimed_at']));
    }
};
