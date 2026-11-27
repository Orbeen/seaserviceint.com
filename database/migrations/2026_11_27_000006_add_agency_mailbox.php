<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('mailboxes')->insertOrIgnore([
            'key' => 'agency', 'address' => config('mailboxes.agency.address'), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        DB::table('mailboxes')->where('key', 'agency')->delete();
    }
};
