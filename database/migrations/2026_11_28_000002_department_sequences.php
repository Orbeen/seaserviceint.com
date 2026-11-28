<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A set of three emails per department; the rows without a department are the General set. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sequence_steps', function (Blueprint $table) {
            $table->dropUnique(['position']);
            $table->foreignId('department_id')->nullable()->after('id')->constrained()->cascadeOnDelete();
            $table->unique(['department_id', 'position']);
        });
        Schema::table('leads', function (Blueprint $table) {
            // The set this lead's emails come from, fixed when it was added; null = General.
            $table->foreignId('sequence_department_id')->nullable()->after('department_id')->constrained('departments');
        });
    }

    public function down(): void
    {
        Schema::table('leads', function (Blueprint $table) {
            $table->dropConstrainedForeignId('sequence_department_id');
        });
        Schema::table('sequence_steps', function (Blueprint $table) {
            $table->dropUnique(['department_id', 'position']);
            $table->dropConstrainedForeignId('department_id');
            $table->unique('position');
        });
    }
};
