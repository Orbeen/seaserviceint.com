<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The mail server's answer to "does this mailbox exist?" (App\Leads\AddressCheck). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('leads', function (Blueprint $table) {
            $table->string('email_check', 20)->nullable()->after('email');
            $table->string('email_check_reply', 255)->nullable()->after('email_check');
            $table->timestamp('email_checked_at')->nullable()->index()->after('email_check_reply');
        });
    }

    public function down(): void
    {
        Schema::table('leads', function (Blueprint $table) {
            $table->dropIndex(['email_checked_at']);
            $table->dropColumn(['email_check', 'email_check_reply', 'email_checked_at']);
        });
    }
};
