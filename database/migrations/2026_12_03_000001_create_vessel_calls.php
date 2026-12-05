<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One arrival of a vessel (name + ETA). Its leads are the addresses we write to for it:
 * one lead per address per department, each with its own sequence. So an address may
 * now be a lead many times, and a contact with only a phone number has no email.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vessel_calls', function (Blueprint $table) {
            $table->id();
            $table->string('vessel', 150);
            $table->string('vessel_key', 150)->index(); // lowercased, single spaces: the same vessel coming again
            $table->dateTime('eta')->index();
            $table->string('company', 150)->nullable();
            $table->string('country', 100)->nullable();
            $table->string('listed_on', 50)->nullable();
            $table->text('note')->nullable();
            $table->timestamps();
            $table->unique(['vessel_key', 'eta']);
        });
        Schema::table('leads', function (Blueprint $table) {
            $table->dropUnique(['email']);
        });
        Schema::table('leads', function (Blueprint $table) {
            $table->string('email')->nullable()->change();
            $table->index('email');
            $table->foreignId('vessel_call_id')->nullable()->after('id')->constrained()->cascadeOnDelete();
            $table->text('phone')->nullable()->after('email');
            $table->string('department_label', 150)->nullable()->after('department_id'); // the sheet's own wording, shown only
        });
    }

    public function down(): void
    {
        Schema::table('leads', function (Blueprint $table) {
            $table->dropConstrainedForeignId('vessel_call_id');
            $table->dropColumn(['phone', 'department_label']);
            $table->dropIndex(['email']);
        });
        Schema::dropIfExists('vessel_calls');
    }
};
