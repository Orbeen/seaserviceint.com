<?php

namespace App\Models;

use App\Enums\LeadStatus;
use App\Enums\MessageStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

class Lead extends Model
{
    protected $guarded = ['id'];

    /** The two campaigns: Phase 1 writes about a vessel coming to Bangladesh, Phase 2 asks to quote or list us as agent. */
    public const PHASES = [1 => 'Phase 1 · Vessels', 2 => 'Phase 2 · Agent list'];

    protected function casts(): array
    {
        return ['status' => LeadStatus::class, 'phase' => 'integer', 'whatsapp' => 'boolean', 'dept_wise' => 'boolean'];
    }

    /** A website as typed ("www.x.com") with https:// in front when it has no scheme; null when empty. */
    public static function website(mixed $url): ?string
    {
        $url = trim((string) $url);

        return $url === '' ? null : (preg_match('#^https?://#i', $url) ? $url : 'https://'.$url);
    }

    /** The phase filter on Leads: "1", "2", or anything else for both. */
    public static function phaseFilter(mixed $value): ?int
    {
        return in_array($value, ['1', '2', 1, 2], true) ? (int) $value : null;
    }

    public function mailbox(): BelongsTo
    {
        return $this->belongsTo(Mailbox::class);
    }

    /** The department filter on Leads and Replies: a department id, "none", or anything else for all. */
    public function scopeInDepartment(Builder $query, mixed $department): void
    {
        if ($department === 'none') {
            $query->whereNull('department_id');
        } elseif (is_string($department) && ctype_digit($department)) {
            $query->where('department_id', (int) $department);
        }
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    /** The department whose emails this lead gets; null = the General emails. */
    public function sequenceDepartment(): BelongsTo
    {
        return $this->belongsTo(Department::class, 'sequence_department_id');
    }

    /** The email that waits only on its time (the one before it was sent), from the loaded messages; null when none. */
    public function nextEmail(): ?Message
    {
        return $this->messages->first(fn ($m) => $m->status === MessageStatus::Scheduled
            && ($m->step === 1 || $this->messages->firstWhere('step', $m->step - 1)?->status === MessageStatus::Sent));
    }

    public function vesselCall(): BelongsTo
    {
        return $this->belongsTo(VesselCall::class);
    }

    /** A real reply: stops this sequence and, for the same vessel call, every other address of the same department. */
    public function replied(): void
    {
        if ($this->status === LeadStatus::Manual) {
            return; // an address that only got a custom email has no sequence and stays out of the Leads list
        }
        $this->halt(LeadStatus::Replied);
        if ($this->vessel_call_id === null && filled($this->email)) { // pasted leads, one per vessel name
            self::whereNull('vessel_call_id')->where('email', $this->email)->where('status', LeadStatus::Active->value)
                ->get()->each->halt(LeadStatus::Replied);
        }
        if ($this->vessel_call_id !== null) {
            // Also the ones the ETA already stopped: a later ETA must not restart a department that answered.
            self::where('vessel_call_id', $this->vessel_call_id)->whereIn('status', [LeadStatus::Active->value, LeadStatus::EtaPassed->value])
                ->when($this->department_id === null, fn ($q) => $q->whereNull('department_id'), fn ($q) => $q->where('department_id', $this->department_id))
                ->get()->each->halt(LeadStatus::Replied);
        }
    }

    /** The address does not work, so every lead of it stops. A real reply or an unsubscribe stays as it is. */
    public function bounced(): void
    {
        self::where('email', $this->email)->whereNotIn('status', [LeadStatus::Unsubscribed->value, LeadStatus::Replied->value, LeadStatus::Bounced->value])
            ->get()->each->halt(LeadStatus::Bounced);
        $this->refresh();
    }

    /** Stops every sequence to this address, for every vessel; CreateVesselCall then never adds it again. */
    public function unsubscribe(): void
    {
        $this->halt(LeadStatus::Unsubscribed);
        if (filled($this->email)) {
            self::where('email', $this->email)->where('status', '!=', LeadStatus::Unsubscribed->value)
                ->get()->each->halt(LeadStatus::Unsubscribed);
        }
    }

    public function messages(): HasMany
    {
        return $this->hasMany(Message::class);
    }

    /** End the sequence: set the status and cancel every email not yet sent. */
    public function halt(LeadStatus $status): void
    {
        DB::transaction(function () use ($status) {
            $this->update(['status' => $status]);
            $this->messages()->where('status', MessageStatus::Scheduled)->update(['status' => MessageStatus::Cancelled]);
        });
    }
}
