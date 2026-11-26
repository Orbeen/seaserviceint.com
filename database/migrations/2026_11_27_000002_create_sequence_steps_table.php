<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sequence_steps', function (Blueprint $table) {
            $table->id();
            $table->unsignedTinyInteger('position')->unique();
            $table->unsignedSmallInteger('day_offset');
            $table->string('subject')->nullable();
            $table->text('body')->nullable();
            $table->timestamps();
        });

        DB::table('sequence_steps')->insert([
            ['position' => 1, 'day_offset' => 0, 'created_at' => now(), 'updated_at' => now()],
            ['position' => 2, 'day_offset' => 2, 'created_at' => now(), 'updated_at' => now()],
            ['position' => 3, 'day_offset' => 4, 'created_at' => now(), 'updated_at' => now()],
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('sequence_steps');
    }
};
