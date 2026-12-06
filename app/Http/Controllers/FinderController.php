<?php

namespace App\Http\Controllers;

use App\Leads\AddressCheck;
use App\Models\DomainFind;
use App\Models\Setting;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Email finder: tries the usual addresses (info@, ops@, crewing@ ...) at a company's
 * domain and lists the ones its mail server says exist. Nothing is sent.
 */
class FinderController extends Controller
{
    public const PER_SUBMIT = 3;

    public const PER_DAY = 30; // domains asked per day: the VPS IP is shared with other sites

    public const KEEP_DAYS = 30;

    public function index(Request $request): View
    {
        $just = DomainFind::whereIn('id', (array) $request->session()->get('found_ids', []))->get();

        return view('finder.index', [
            'just' => $just,
            'recent' => DomainFind::latest('checked_at')->limit(50)->get(),
            'names' => Setting::text('finder_names'),
            'left' => max(0, self::PER_DAY - DomainFind::where('checked_at', '>=', today())->count()),
        ]);
    }

    public function store(Request $request, AddressCheck $check): RedirectResponse
    {
        $request->validate(['domains' => ['required', 'string', 'max:2000']]);
        $domains = collect(preg_split('/[\s,;]+/', (string) $request->input('domains')))->map(self::domain(...))->filter()->unique()->values();
        if ($domains->isEmpty()) {
            throw ValidationException::withMessages(['domains' => 'Write a website or domain, for example example.com.']);
        }
        if ($domains->count() > self::PER_SUBMIT) {
            throw ValidationException::withMessages(['domains' => 'At most '.self::PER_SUBMIT.' domains at a time: each takes a few seconds.']);
        }

        $names = Setting::lines('finder_names');
        $ids = Cache::lock('email-finder', 120)->get(function () use ($domains, $check, $names, $request) {
            set_time_limit(120);
            $ids = [];
            foreach ($domains as $domain) {
                $known = DomainFind::firstWhere('domain', $domain);
                if (! $known || $known->checked_at->lt(now()->subDays(self::KEEP_DAYS))) {
                    if (DomainFind::where('checked_at', '>=', today())->count() >= self::PER_DAY) {
                        break;
                    }
                    [$status, $found, $reply] = $check->find($domain, $names);
                    $known = DomainFind::updateOrCreate(['domain' => $domain], [
                        'status' => $status, 'found' => $found, 'reply' => mb_substr($reply, 0, 250),
                        'user_id' => $request->user()->id, 'checked_at' => now(),
                    ]);
                }
                $ids[] = $known->id;
            }

            return $ids;
        });
        if ($ids === false) {
            throw ValidationException::withMessages(['domains' => 'Another search is running. Try again in a minute.']);
        }

        $asked = count($ids);
        $message = $asked < $domains->count() ? "Today's limit of ".self::PER_DAY.' domains is used up; '.($domains->count() - $asked).' not checked.' : null;

        return redirect()->route('finder.index')->with('found_ids', $ids)->with($message ? 'error' : 'status', $message ?? 'Done.');
    }

    public function names(Request $request): RedirectResponse
    {
        $v = $request->validate(['finder_names' => ['required', 'string', 'max:3000', 'regex:/^[a-zA-Z0-9._\-\s]+$/']], [
            'finder_names.regex' => 'Only the part before the @: letters, numbers, dots, dashes, one per line.',
        ]);
        Setting::updateOrCreate(['key' => 'finder_names'], ['value' => trim($v['finder_names'])]);

        return redirect()->route('finder.index')->with('status', 'Saved. The first '.AddressCheck::MAX_NAMES.' are tried.');
    }

    /** "https://www.Example.com/contact", "ops@example.com" or "example.com" → "example.com"; null when it is not a domain. */
    public static function domain(string $value): ?string
    {
        $value = mb_strtolower(trim($value));
        $host = str_contains($value, '@') ? substr(strrchr($value, '@'), 1) : (parse_url(str_contains($value, '//') ? $value : "http://{$value}", PHP_URL_HOST) ?: '');
        $host = preg_replace('/^www\./', '', rtrim($host, '.'));

        return preg_match('/^(?=.{4,190}$)([a-z0-9]([a-z0-9-]*[a-z0-9])?\.)+[a-z]{2,}$/', $host) ? $host : null;
    }
}
