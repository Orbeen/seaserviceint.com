<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One row per email: the three sequence emails (direction out, step 1-3),
 * manual answers (out, step null) and received mail (in, step null).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lead_id')->constrained()->cascadeOnDelete();
            $table->foreignId('mailbox_id')->constrained();
            $table->string('direction', 3);
            $table->unsignedTinyInteger('step')->nullable();
            $table->string('status', 20)->index();
            $table->timestamp('due_at')->nullable()->index();
            $table->timestamp('claimed_at')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('received_at')->nullable();
            $table->timestamp('read_at')->nullable();
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->boolean('is_auto')->default(false);
            $table->string('from_address')->nullable();
            $table->string('subject')->nullable();
            $table->longText('body')->nullable();
            $table->string('message_id')->nullable()->index();
            $table->string('in_reply_to')->nullable();
            $table->string('thread_id')->nullable()->index();
            $table->string('remote_id')->nullable();
            $table->text('error')->nullable();
            $table->timestamps();

            $table->unique(['lead_id', 'step']);
            $table->unique(['mailbox_id', 'remote_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('messages');
    }
};
