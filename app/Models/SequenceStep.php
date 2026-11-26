<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** The three email templates. Only step 1 has a subject; follow-ups reply in its thread. */
class SequenceStep extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['position' => 'integer', 'day_offset' => 'integer'];
    }

    public static function allReady(): bool
    {
        $steps = static::orderBy('position')->get();

        return $steps->count() === 3
            && filled($steps[0]->subject)
            && $steps->every(fn (self $s) => filled($s->body));
    }
}
