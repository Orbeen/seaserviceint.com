<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A website a keyword search (or a paste) found. */
class Site extends Model
{
    public const STATUSES = [
        'kept' => 'Ready to add', 'pending' => 'Waiting for check', 'rejected' => 'Not relevant', 'no_email' => 'No email',
        'failed' => 'Check failed', 'added' => 'Added to leads', 'dismissed' => 'Dismissed',
    ];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['checked_at' => 'datetime'];
    }

    public function keyword(): BelongsTo
    {
        return $this->belongsTo(Keyword::class);
    }

    /** "https://www.Acme.com/contact" -> "acme.com"; null when it is not a domain. */
    public static function domainOf(string $raw): ?string
    {
        $host = parse_url(str_contains($raw, '://') ? trim($raw) : 'http://'.trim($raw), PHP_URL_HOST);
        $host = preg_replace('/^www\./', '', mb_strtolower((string) $host));

        return strlen($host) <= 191 && preg_match('/^([a-z0-9-]+\.)+[a-z]{2,}$/', $host) ? $host : null;
    }

    /** "acme-shipping.com" -> "Acme Shipping": the default company name in the greeting. */
    public function companyGuess(): string
    {
        return ucwords(str_replace(['-', '_'], ' ', explode('.', $this->domain)[0]));
    }
}
