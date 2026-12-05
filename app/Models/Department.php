<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A team at the companies we email (Operations, Purchasing, ...), used in the greeting and as a filter. */
class Department extends Model
{
    protected $guarded = ['id'];

    /** Where "Auto" leads of this department are sent from; null = take turns. */
    public function mailbox(): BelongsTo
    {
        return $this->belongsTo(Mailbox::class);
    }

    public function leads(): HasMany
    {
        return $this->hasMany(Lead::class);
    }

    /** The department with this name, ignoring case. */
    public static function named(string $name): ?self
    {
        return self::whereRaw('lower(name) = ?', [mb_strtolower(trim($name))])->first();
    }
}
