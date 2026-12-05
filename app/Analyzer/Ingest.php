<?php

namespace App\Analyzer;

use App\Models\Lead;
use App\Models\Setting;
use App\Models\Site;

/** Raw domains in -> new pending sites. Skips bad, blocked, already known and already contacted domains. */
class Ingest
{
    /** @param  iterable<array{domain: string, email?: ?string}>  $rows  @return int sites added */
    public static function run(iterable $rows, ?int $keywordId = null): int
    {
        $blocked = Setting::lines('blocked_domains');
        $added = 0;
        foreach ($rows as $row) {
            $domain = Site::domainOf((string) ($row['domain'] ?? ''));
            if ($domain === null || self::isBlocked($domain, $blocked)
                || Site::where('domain', $domain)->exists() || Lead::where('email', 'like', '%@'.$domain)->exists()) {
                continue;
            }
            Site::create(['domain' => $domain, 'keyword_id' => $keywordId, 'snippet_email' => mb_substr((string) ($row['email'] ?? ''), 0, 500) ?: null]);
            $added++;
        }

        return $added;
    }

    /** A blocked domain also blocks its subdomains. */
    public static function isBlocked(string $domain, array $blocked): bool
    {
        foreach ($blocked as $b) {
            if ($domain === $b || str_ends_with($domain, '.'.$b)) {
                return true;
            }
        }

        return false;
    }
}
