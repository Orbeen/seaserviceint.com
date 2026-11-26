<?php

namespace App\Models;

use App\Casts\EncryptedOrNull;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One of the two sending mailboxes: key 'office' (SMTP/IMAP, password in .env)
 * or 'gmail' (Gmail API, refresh token in `secret`, encrypted).
 */
class Mailbox extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['secret'];

    protected function casts(): array
    {
        return [
            'secret' => EncryptedOrNull::class,
            'daily_limit' => 'integer',
            'paused_until' => 'datetime',
            'last_synced_at' => 'datetime',
        ];
    }

    public function isConnected(): bool
    {
        return match ($this->key) {
            'office' => filled(config('mailboxes.office.password')),
            'gmail' => filled($this->secret),
            default => false,
        };
    }

    public function label(): string
    {
        return $this->key === 'gmail' ? 'Gmail' : 'Office';
    }

    public function leads(): HasMany
    {
        return $this->hasMany(Lead::class);
    }

    public function messages(): HasMany
    {
        return $this->hasMany(Message::class);
    }
}
