<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** What the Leads table shows of a contact beyond its email: the company's IMO number, address, website, and whether its phone is on WhatsApp. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('leads', function (Blueprint $table) {
            $table->string('company_imo', 20)->nullable()->after('company');
            $table->string('address', 500)->nullable()->after('company_imo');
            $table->string('website', 255)->nullable()->after('address');
            $table->boolean('whatsapp')->default(false)->after('phone');
        });
    }

    public function down(): void
    {
        Schema::table('leads', function (Blueprint $table) {
            $table->dropColumn(['company_imo', 'address', 'website', 'whatsapp']);
        });
    }
};
