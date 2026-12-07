<?php

namespace App\Models;

use App\Enums\LeadStatus;
use App\Enums\MessageStatus;
use App\Sequence\Sender;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

/** One arrival of a vessel. Emails go through the ETA day (Bangladesh time) and never after it. */
class VesselCall extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['eta' => 'datetime'];
    }

    public function leads(): HasMany
    {
        return $this->hasMany(Lead::class);
    }

    /** "  Akij   Wave " and "AKIJ WAVE" are the same vessel. */
    public static function key(string $vessel): string
    {
        return mb_strtolower(trim(preg_replace('/\s+/', ' ', $vessel)));
    }

    public function etaPassed(): bool
    {
        return $this->eta->lt(today());
    }

    /**
     * Sets a new ETA. When its day is not over, sequences that stopped as "ETA passed" go on
     * where they stopped (their unsent emails keep the times they had), and finished ones
     * get their next email when the new ETA leaves a day for it.
     *
     * @return int sequences restarted
     */
    public function moveEta(CarbonInterface $eta): int
    {
        return DB::transaction(function () use ($eta) {
            $this->update(['eta' => $eta]);
            if ($this->etaPassed()) {
                return 0;
            }
            $stopped = $this->leads()->where('status', LeadStatus::EtaPassed->value)->get();
            foreach ($stopped as $lead) {
                $lead->messages()->whereNotNull('step')->where('status', MessageStatus::Cancelled->value)->update(['status' => MessageStatus::Scheduled->value]);
                $lead->update(['status' => LeadStatus::Active]);
            }

            $finished = $this->leads()->where('status', LeadStatus::Finished->value)->get()->filter(fn (Lead $lead) => app(Sender::class)->resume($lead));

            return $stopped->count() + $finished->count();
        });
    }

    /** 1 for the first arrival we know of this vessel, 2 for the second ("2nd time"), ... */
    public function visit(): int
    {
        return 1 + self::where('vessel_key', $this->vessel_key)->where('eta', '<', $this->eta)->count();
    }
}
