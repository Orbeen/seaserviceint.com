<?php

namespace App\Analyzer;

use App\Models\KeywordRun;
use App\Models\Lead;
use App\Models\Setting;
use App\Models\Site;

/** Raw domains in -> new pending sites. Skips bad, blocked, already known and already contacted domains. */
class Ingest
{
    /** Why each domain was or was not added, as shown on the Keywords page. */
    public const REPORT = ['added' => 'Added', 'blocked' => 'Blocked', 'lead' => 'Already a lead', 'known' => 'Already in Analyzer', 'duplicate' => 'Listed twice', 'invalid' => 'Not a website'];

    /** @param  iterable<array{domain: string, email?: ?string}>  $rows  @return array<string, int> keys of REPORT */
    public static function run(iterable $rows, ?KeywordRun $run = null, ?int $userId = null): array
    {
        $blocked = Setting::lines('blocked_domains');
        $report = array_fill_keys(array_keys(self::REPORT), 0);
        $seen = [];
        foreach ($rows as $row) {
            $domain = Site::domainOf((string) ($row['domain'] ?? ''));
            $why = match (true) {
                $domain === null => 'invalid',
                isset($seen[$domain]) => 'duplicate',
                self::isBlocked($domain, $blocked) => 'blocked',
                Lead::where('email', 'like', '%@'.$domain)->exists() => 'lead',
                Site::where('domain', $domain)->exists() => 'known',
                // createOrFirst: two searches finding the same new site at once must skip, not crash on the unique domain.
                default => Site::createOrFirst(['domain' => $domain], [
                    'keyword_id' => $run?->keyword_id, 'keyword_run_id' => $run?->id, 'user_id' => $userId ?? $run?->user_id,
                    'snippet_email' => mb_substr((string) ($row['email'] ?? ''), 0, 500) ?: null,
                ])->wasRecentlyCreated ? 'added' : 'known',
            };
            $seen[(string) $domain] = true;
            $report[$why]++;
        }

        return $report;
    }

    /** "3 added. Skipped: 1 blocked, 2 already in Analyzer." after a paste or an upload. */
    public static function summary(array $report): string
    {
        $skipped = array_filter(array_map(fn ($key, $label) => $key !== 'added' && $report[$key] ? $report[$key].' '.mb_strtolower($label) : null, array_keys(self::REPORT), self::REPORT));

        return $report['added'].' website(s) added.'.($skipped ? ' Skipped: '.implode(', ', $skipped).'.' : '');
    }

    /** "Added: 3 | Blocked: 1" for the tooltip on the Unique number. */
    public static function describe(?array $report): string
    {
        return implode(' | ', array_filter(array_map(fn ($key, $label) => ($report[$key] ?? 0) || $key === 'added' ? $label.': '.($report[$key] ?? 0) : null,
            array_keys(self::REPORT), self::REPORT)));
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
