<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Keyword extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['urgent' => 'boolean', 'map_search' => 'boolean', 'control_at' => 'datetime', 'searched_at' => 'datetime'];
    }

    /** "  Ship   Chandler " and "ship chandler" are the same keyword. */
    public static function clean(string $keyword): string
    {
        return mb_substr(mb_strtolower(trim(preg_replace('/\s+/u', ' ', $keyword))), 0, 191);
    }
}
