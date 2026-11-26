<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('leads', function (Blueprint $table) {
            $table->id();
            $table->string('email')->unique();
            $table->string('name', 100)->nullable();
            $table->string('company', 150)->nullable();
            $table->string('send_choice', 10);
            $table->foreignId('mailbox_id')->constrained();
            $table->string('status', 20)->default('active')->index();
            $table->string('unsubscribe_token', 64)->unique();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('leads');
    }
};
