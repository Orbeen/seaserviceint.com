<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One domain the Email finder asked about (App\Leads\AddressCheck::find). */
class DomainFind extends Model
{
    public const STATUSES = ['ok' => 'Checked', 'catch_all' => 'Accepts any address', 'unknown' => 'No clear answer'];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['found' => 'array', 'checked_at' => 'datetime'];
    }
}
