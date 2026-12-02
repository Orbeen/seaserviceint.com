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

    protected function casts(): array
    {
        return ['status' => LeadStatus::class];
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

    public function messages(): HasMany
    {
        return $this->hasMany(Message::class);
    }

    /**
     * Unsubscribe or bounce applies to the address, so every lead of it stops (one per vessel).
     * A lead that already unsubscribed keeps that status; a bounce does not overwrite a real reply.
     * A reply covers the address too, but only stops the other leads that are still running.
     */
    public function haltAddress(LeadStatus $status): void
    {
        foreach (self::where('email', $this->email)->get() as $lead) {
            if ($lead->status === LeadStatus::Unsubscribed || ($status === LeadStatus::Bounced && $lead->status === LeadStatus::Replied)) {
                continue;
            }
            if ($status === LeadStatus::Replied && ! $lead->is($this) && $lead->status !== LeadStatus::Active) {
                continue;
            }
            $lead->halt($status);
        }
        $this->refresh();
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
