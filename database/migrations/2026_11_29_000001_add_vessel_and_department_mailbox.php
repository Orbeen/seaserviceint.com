<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('leads', function (Blueprint $table) {
            $table->string('vessel', 150)->nullable()->after('company');
        });
        Schema::table('departments', function (Blueprint $table) {
            // The mailbox an "Auto" lead of this department is sent from; null = take turns.
            $table->foreignId('mailbox_id')->nullable()->after('name')->constrained()->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('departments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('mailbox_id');
        });
        Schema::table('leads', function (Blueprint $table) {
            $table->dropColumn('vessel');
        });
    }
};
