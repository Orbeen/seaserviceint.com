<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Addresses of deleted bounced leads: the lead is gone, but the address must not be added again. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('blocked_addresses', function (Blueprint $table) {
            $table->string('email')->primary();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('blocked_addresses');
    }
};
