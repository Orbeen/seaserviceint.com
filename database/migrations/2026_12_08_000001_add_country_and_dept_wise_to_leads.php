<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A contact's own country (its company's), and whether it came from the Dept Wise Contact sheet (the Companies tab) rather than Main Contacts (the Vessels tab). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('leads', function (Blueprint $table) {
            $table->string('country', 100)->nullable()->after('address');
            $table->boolean('dept_wise')->default(false)->after('vessel_call_id');
        });
    }

    public function down(): void
    {
        Schema::table('leads', function (Blueprint $table) {
            $table->dropColumn(['country', 'dept_wise']);
        });
    }
};
