<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * The email templates of one set (three or more): General (department_id null) or a department's
 * own, in Phase 1; Phase 2 has one set of its own (department_id null). Only step 1 has a
 * subject; follow-ups reply in its thread.
 */
class SequenceStep extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['position' => 'integer', 'day_offset' => 'integer', 'phase' => 'integer'];
    }

    /** The steps of one set: a department id, or null for General (Phase 2 only has General). */
    public function scopeForSet(Builder $query, ?int $departmentId, int $phase = 1): void
    {
        $query->where('phase', $phase);
        $departmentId === null ? $query->whereNull('department_id') : $query->where('department_id', $departmentId);
    }

    /** The template of a sequence email: 1 to the last, then 2 to the last take turns (vessel leads go on until the ETA). */
    public static function positionFor(int $step, int $size = 3): int
    {
        return $step <= $size ? $step : 2 + ($step - 2) % ($size - 1);
    }

    public static function allReady(?int $departmentId = null, int $phase = 1): bool
    {
        $steps = static::forSet($departmentId, $phase)->orderBy('position')->get();

        return $steps->count() >= 3
            && filled($steps[0]->subject)
            && $steps->every(fn (self $s) => filled($s->body));
    }

    /** The set a new lead of this department gets: the department's own when complete, else General (null). Phase 2 is always General. */
    public static function setFor(?int $departmentId, int $phase = 1): ?int
    {
        return $phase === 1 && $departmentId !== null && static::allReady($departmentId) ? $departmentId : null;
    }

    /** Creates a department's three empty steps (gaps 0, 2, 4) if it has none yet. */
    public static function ensureSet(int $departmentId): void
    {
        foreach ([1 => 0, 2 => 2, 3 => 4] as $position => $days) {
            static::firstOrCreate(['department_id' => $departmentId, 'position' => $position], ['day_offset' => $days]);
        }
    }
}
