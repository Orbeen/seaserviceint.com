<?php

namespace App\Http\Controllers;

use App\Analyzer\Ingest;
use App\Models\Keyword;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * The keyword list. The server never searches Google: the page hands a keyword to the SERP Scrapper
 * extension, which posts the domains it found back to results(). A "run" is the keyword itself.
 */
class KeywordController extends Controller
{
    /** How long a Stop may wait for the extension's partial results before the search is closed anyway. */
    private const STOP_GRACE_SECONDS = 25;

    public function index(): View
    {
        return view('keywords.index', [
            'keywords' => Keyword::orderByRaw("case status when 'searching' then 0 when 'pending' then 1 else 2 end")
                ->orderByDesc('urgent')->orderByDesc('searched_at')->orderBy('id')->paginate(100),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $v = $request->validate([
            'keywords' => ['required', 'string', 'max:600000'],
            'urgent' => ['nullable', 'boolean'],
            'language' => ['nullable', 'alpha', 'size:2'],
            'country' => ['nullable', 'alpha', 'size:2'],
            'max_pages' => ['nullable', 'integer', 'min:1', 'max:30'],
            'map_search' => ['nullable', 'boolean'],
        ]);
        $lines = array_unique(array_filter(array_map([Keyword::class, 'clean'], preg_split('/[\r\n]+/', $v['keywords'])), fn ($k) => $k !== ''));
        $options = [
            'urgent' => (bool) ($v['urgent'] ?? false), 'language' => $v['language'] ?? null, 'country' => $v['country'] ?? null,
            'max_pages' => $v['max_pages'] ?? null, 'map_search' => (bool) ($v['map_search'] ?? false),
        ];
        $added = 0;
        foreach (array_slice($lines, 0, 3000) as $line) {
            $added += Keyword::firstOrCreate(['keyword' => $line], $options)->wasRecentlyCreated ? 1 : 0;
        }

        return redirect()->route('keywords.index')->with('status', "{$added} keyword(s) added, ".(count($lines) - $added).' already there.');
    }

    public function destroy(Request $request): RedirectResponse
    {
        $ids = $request->validate(['ids' => ['required', 'array'], 'ids.*' => ['integer']])['ids'];
        $deleted = Keyword::whereIn('id', $ids)->where('status', '!=', 'searching')->delete();

        return redirect()->route('keywords.index')->with('status', "{$deleted} keyword(s) deleted.");
    }

    public function search(Keyword $keyword): JsonResponse
    {
        $claimed = Keyword::whereKey($keyword->id)->where('status', '!=', 'searching')
            ->update(['status' => 'searching', 'control' => null, 'control_at' => null, 'last_error' => null, 'updated_at' => now()]);
        if (! $claimed) {
            return response()->json(['ok' => false, 'error' => 'This keyword is already being searched. Stop it first if it is stuck.'], 409);
        }

        return response()->json([
            'ok' => true, 'keyword_id' => $keyword->id, 'run_id' => $keyword->id, 'keyword' => $keyword->keyword,
            'language' => $keyword->language, 'country' => $keyword->country, 'max_pages' => $keyword->max_pages,
            'map_search' => $keyword->map_search, 'ingest_url' => route('keywords.results', $keyword),
        ]);
    }

    /** Called by the extension with the member's session cookie and the page's CSRF token. */
    public function results(Request $request, Keyword $keyword): JsonResponse
    {
        // The extension posts again after a timeout or on Stop: a second copy must not reset the counts.
        if ($keyword->status === 'done') {
            return response()->json(['ok' => true, 'status' => 'done']);
        }
        $v = $request->validate([
            'domains' => ['array', 'max:5000'],
            'domains.*.domain' => ['required', 'string', 'max:255'],
            'domains.*.email' => ['nullable', 'string', 'max:500'],
            'error' => ['nullable', 'string', 'max:2000'],
        ]);
        if (filled($v['error'] ?? null)) {
            $keyword->update(['status' => 'error', 'control' => null, 'last_error' => mb_substr($v['error'], 0, 1000)]);

            return response()->json(['ok' => true, 'status' => 'error']);
        }
        $domains = $v['domains'] ?? [];
        $keyword->update([
            'added_count' => Ingest::run($domains, $keyword->id), 'results_count' => count($domains),
            'status' => 'done', 'control' => null, 'last_error' => null, 'searched_at' => now(),
        ]);

        return response()->json(['ok' => true, 'status' => 'done']);
    }

    public function control(Request $request, Keyword $keyword): JsonResponse
    {
        $v = $request->validate(['action' => ['required', 'in:pause,resume,stop,abort'], 'reason' => ['nullable', 'string', 'max:190']]);
        if ($keyword->status !== 'searching') {
            return response()->json(['ok' => false, 'error' => 'This search is not running any more.'] + $this->runState($keyword), 409);
        }
        match (true) {
            $v['action'] === 'pause' && $keyword->control !== 'stop' => $keyword->update(['control' => 'paused']),
            $v['action'] === 'resume' && $keyword->control === 'paused' => $keyword->update(['control' => null]),
            $v['action'] === 'stop' => $keyword->update(['control' => 'stop', 'control_at' => now()]),
            $v['action'] === 'abort' => $keyword->update(['status' => 'error', 'control' => null, 'last_error' => $v['reason'] ?? 'Stopped.']),
            default => null,
        };

        return response()->json(['ok' => true] + $this->runState($keyword));
    }

    public function state(Request $request): JsonResponse
    {
        $ids = array_slice(array_map('intval', (array) $request->query('ids', [])), 0, 200);
        $runs = Keyword::whereIn('id', $ids)->get()->map(function (Keyword $k) {
            if ($k->status === 'searching' && $k->control === 'stop' && $k->control_at?->lt(now()->subSeconds(self::STOP_GRACE_SECONDS))) {
                $k->update(['status' => 'error', 'control' => null, 'last_error' => 'Stopped.']);
            }

            return $this->runState($k);
        });

        return response()->json(['runs' => $runs]);
    }

    private function runState(Keyword $k): array
    {
        return ['id' => $k->id, 'status' => $k->status, 'control' => $k->status === 'searching' ? $k->control : null];
    }
}
