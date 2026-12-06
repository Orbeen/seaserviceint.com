<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Keyword extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['urgent' => 'boolean', 'map_search' => 'boolean'];
    }

    public function runs(): HasMany
    {
        return $this->hasMany(KeywordRun::class);
    }

    public function latestRun(): HasOne
    {
        return $this->hasOne(KeywordRun::class)->latestOfMany();
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** "  Ship   Chandler " and "ship chandler" are the same keyword. */
    public static function clean(string $keyword): string
    {
        return mb_substr(mb_strtolower(trim(preg_replace('/\s+/u', ' ', $keyword))), 0, 191);
    }
}
