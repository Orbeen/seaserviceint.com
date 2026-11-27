<?php

namespace App\Models;

use App\Casts\EncryptedOrNull;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A sending mailbox: 'office' or 'agency' (SMTP/IMAP, password in .env)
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
            'office', 'agency' => filled(config("mailboxes.{$this->key}.password")),
            'gmail' => filled($this->secret),
            default => false,
        };
    }

    public function label(): string
    {
        return ucfirst($this->key);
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
