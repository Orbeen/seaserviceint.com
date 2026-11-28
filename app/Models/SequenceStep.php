<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * The three email templates of one set: General (department_id null) or a department's own.
 * Only step 1 has a subject; follow-ups reply in its thread.
 */
class SequenceStep extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['position' => 'integer', 'day_offset' => 'integer'];
    }

    /** The steps of one set: a department id, or null for General. */
    public function scopeForSet(Builder $query, ?int $departmentId): void
    {
        $departmentId === null ? $query->whereNull('department_id') : $query->where('department_id', $departmentId);
    }

    public static function allReady(?int $departmentId = null): bool
    {
        $steps = static::forSet($departmentId)->orderBy('position')->get();

        return $steps->count() === 3
            && filled($steps[0]->subject)
            && $steps->every(fn (self $s) => filled($s->body));
    }

    /** The set a new lead of this department gets: the department's own when complete, else General (null). */
    public static function setFor(?int $departmentId): ?int
    {
        return $departmentId !== null && static::allReady($departmentId) ? $departmentId : null;
    }

    /** Creates a department's three empty steps (gaps 0, 2, 4) if it has none yet. */
    public static function ensureSet(int $departmentId): void
    {
        foreach ([1 => 0, 2 => 2, 3 => 4] as $position => $days) {
            static::firstOrCreate(['department_id' => $departmentId, 'position' => $position], ['day_offset' => $days]);
        }
    }
}
