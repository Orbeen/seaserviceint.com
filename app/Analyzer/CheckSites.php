<?php

namespace App\Analyzer;

use App\Models\Lead;
use App\Models\Setting;
use App\Models\Site;
use App\Support\SafeFetch;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

/**
 * Cron: a few pending sites at a time. The Python analyzer finds the contact email; a site is kept
 * only when it has one AND its homepage has at least one of the words in Settings.
 */
class CheckSites
{
    private const CHUNK = 5;

    /** Reads a homepage; replaced in tests. @var callable(string): array{0:int, 1:array, 2:string} */
    public $fetch = [SafeFetch::class, 'fetch'];

    /** @return int sites that got a verdict */
    public function run(): int
    {
        $url = rtrim((string) config('services.site_quality.url'), '/');
        $key = (string) config('services.site_quality.key');
        $words = Setting::lines('relevance_words');
        if ($url === '' || $key === '' || $words === []) {
            return 0;
        }
        $sites = Site::where('status', 'pending')->orderBy('id')->limit(self::CHUNK)->get();
        if ($sites->isEmpty()) {
            return 0;
        }

        try {
            $response = Http::withHeaders(['X-API-Key' => $key])->connectTimeout(10)->timeout(90)->post($url.'/analyze', [
                'domains' => $sites->pluck('domain')->all(),
                'known_emails' => (object) $sites->filter(fn ($s) => filled($s->snippet_email))->pluck('snippet_email', 'domain')->all(),
            ]);
        } catch (ConnectionException $e) {
            // Down: they stay pending. Timed out: fail them, so one slow chunk cannot block the queue for good.
            if (str_contains($e->getMessage(), 'timed out')) {
                $sites->each(fn ($s) => $this->verdict($s, 'failed', 'The analyzer took too long.'));
            }
            report($e);

            return 0;
        }
        if (in_array($response->status(), [502, 503, 504], true)) {
            return 0;
        }
        if (! $response->successful()) {
            $sites->each(fn ($s) => $this->verdict($s, 'failed', 'The analyzer answered HTTP '.$response->status().'.'));

            return $sites->count();
        }

        $results = collect($response->json('results', []))->keyBy(fn ($r) => strtolower($r['Domain'] ?? ''));
        foreach ($sites as $site) {
            try {
                $this->judge($site, $results->get($site->domain), $words);
            } catch (Throwable $e) {
                report($e);
                $this->verdict($site, 'failed', Str::limit($e->getMessage(), 200));
            }
        }

        return $sites->count();
    }

    private function judge(Site $site, ?array $result, array $words): void
    {
        if (($result['Status'] ?? '') !== 'OK') {
            $this->verdict($site, 'failed', 'Site unreachable or blocked.');

            return;
        }
        $email = self::email((string) ($result['Contact Email'] ?? '')) ?? self::email((string) $site->snippet_email);
        $phone = trim((string) ($result['Phone'] ?? ''));
        $site->phone = in_array($phone, ['', '-'], true) ? null : mb_substr($phone, 0, 500);
        if ($email === null) {
            $this->verdict($site, 'no_email', 'No contact email found.');

            return;
        }
        $site->email = $email;
        if (Lead::where('email', $email)->exists()) {
            $this->verdict($site, 'rejected', 'This email is already a lead.');

            return;
        }
        [$status, , $html] = ($this->fetch)('https://'.$site->domain.'/');
        if ($status !== 200) {
            $this->verdict($site, 'failed', 'The homepage answers '.$status.'.');

            return;
        }
        $matched = self::matched($html, $words);
        if ($matched === []) {
            $this->verdict($site, 'rejected', 'None of your words on the homepage.');

            return;
        }
        $site->matched_words = mb_substr(implode(', ', $matched), 0, 500);
        $this->verdict($site, 'kept', null);
    }

    private function verdict(Site $site, string $status, ?string $note): void
    {
        $site->fill(['status' => $status, 'note' => $note, 'checked_at' => now()])->save();
    }

    /** The first real address in the text; no-reply and placeholder addresses are ignored. */
    public static function email(string $text): ?string
    {
        foreach (preg_split('/[\s,;|]+/', mb_strtolower($text), -1, PREG_SPLIT_NO_EMPTY) as $candidate) {
            if (filter_var($candidate, FILTER_VALIDATE_EMAIL) && strlen($candidate) <= 255
                && ! preg_match('/^(no-?reply|do-?not-?reply|example|test)@|@(example|domain|yourdomain|email)\./', $candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    /** Words found at the start of a word in the visible text ("ship" matches "shipping", not "relationship"). */
    public static function matched(string $html, array $words): array
    {
        $text = strip_tags(preg_replace(['/<(script|style)\b.*?<\/\1>/is', '/</'], [' ', ' <'], mb_scrub($html)));
        $text = preg_replace('/\s+/u', ' ', html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8'));

        return array_values(array_filter($words, fn ($w) => preg_match('/(?<!\p{L})'.preg_quote($w, '/').'/iu', $text) === 1));
    }
}
