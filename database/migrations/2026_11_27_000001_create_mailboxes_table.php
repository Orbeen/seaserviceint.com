<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mailboxes', function (Blueprint $table) {
            $table->id();
            $table->string('key', 20)->unique();
            $table->string('address');
            $table->text('secret')->nullable();
            $table->unsignedInteger('daily_limit')->default(40);
            $table->text('sync_cursor')->nullable();
            $table->timestamp('paused_until')->nullable();
            $table->text('last_error')->nullable();
            $table->timestamp('last_synced_at')->nullable();
            $table->timestamps();
        });

        DB::table('mailboxes')->insert([
            ['key' => 'gmail', 'address' => config('mailboxes.gmail.address'), 'created_at' => now(), 'updated_at' => now()],
            ['key' => 'office', 'address' => config('mailboxes.office.address'), 'created_at' => now(), 'updated_at' => now()],
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('mailboxes');
    }
};
