<?php

namespace App\Http\Controllers;

use App\Analyzer\Ingest;
use App\Models\Keyword;
use App\Models\KeywordRun;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\View\View;
use Throwable;

/**
 * The keyword list. The server never searches Google: the page hands a keyword to the SERP Scrapper
 * extension, which posts the domains it found back to results(). Each search is its own KeywordRun.
 * Keywords stays the to-do list (no finished search yet); a keyword moves to the KPI page once one finishes.
 */
class KeywordController extends Controller
{
    /** How long a Stop may wait for the extension's partial results before the search is closed anyway. */
    private const STOP_GRACE_SECONDS = 25;

    private const PAGE_SIZES = [25, 50, 100, 200];

    public function index(Request $request): View
    {
        $query = $this->filtered($request, KeywordRun::whereDoesntHave('keyword.runs', fn ($q) => $q->where('status', 'done')));
        if (in_array($request->query('status'), ['pending', 'searching', 'error'], true)) {
            $query->where('status', $request->query('status'));
        }
        if (preg_match('/^(\d*)\|(.+)$/', (string) $request->query('batch'), $m)) {
            $query->whereHas('keyword', fn ($q) => $q->where('user_id', $m[1] ?: null)->where('created_at', $m[2]));
        }
        $runs = $query->with(['keyword.user', 'user'])
            ->orderByDesc(Keyword::select('urgent')->whereColumn('keywords.id', 'keyword_runs.keyword_id'))->orderBy('id')
            ->paginate($this->pageSize($request))->withQueryString();
        KeywordRun::withPageInfo($runs->getCollection());

        // Keywords added together (same person, same moment) and how many of them still wait for a search.
        $batches = Keyword::whereIn('created_at', $runs->pluck('keyword.created_at')->unique())
            ->withExists(['runs as searched' => fn ($q) => $q->where('status', 'done')])->get(['id', 'user_id', 'created_at'])
            ->groupBy(fn ($k) => $k->user_id.'|'.$k->created_at)
            ->map(fn ($ks) => ['total' => $ks->count(), 'left' => $ks->where('searched', false)->count()]);

        return view('keywords.index', [
            'runs' => $runs, 'batches' => $batches, 'users' => User::orderBy('name')->get(['id', 'name']), 'pageSizes' => self::PAGE_SIZES,
        ]);
    }

    /** Keywords KPI: every keyword with a finished search, one row per search. */
    public function kpi(Request $request): View
    {
        $query = $this->filtered($request, KeywordRun::whereHas('keyword.runs', fn ($q) => $q->where('status', 'done')));
        $done = (clone $query)->where('status', 'done');
        $timed = (clone $done)->whereNotNull('duration_seconds');
        $runs = $query->with(['keyword.user', 'user'])->orderByRaw('coalesce(searched_at, created_at) desc')->orderByDesc('id')
            ->paginate($this->pageSize($request))->withQueryString();
        KeywordRun::withPageInfo($runs->getCollection());

        return view('keywords.kpi', [
            'runs' => $runs, 'users' => User::orderBy('name')->get(['id', 'name']), 'pageSizes' => self::PAGE_SIZES,
            'doneRuns' => (clone $done)->count(), 'keywords' => (clone $done)->distinct()->count('keyword_id'),
            'results' => (int) (clone $done)->sum('results_count'), 'timed' => (clone $timed)->count(),
            'avgDuration' => ($avg = (clone $timed)->avg('duration_seconds')) === null ? null : (int) round($avg),
        ]);
    }

    /** Filters shared by Keywords and Keywords KPI: keyword text, search date and who added it. */
    private function filtered(Request $request, Builder $query): Builder
    {
        $request->validate(['date_from' => ['nullable', 'date'], 'date_to' => ['nullable', 'date'], 'search' => ['nullable', 'string', 'max:191']]);
        if (filled($request->query('search'))) {
            $query->whereHas('keyword', fn ($q) => $q->where('keyword', 'like', '%'.Keyword::clean($request->query('search')).'%'));
        }
        if (filled($request->query('date_from'))) {
            $query->where(fn ($q) => $q->where('searched_at', '>=', Carbon::parse($request->query('date_from'))->startOfDay())
                ->orWhere(fn ($q) => $q->whereNull('searched_at')->where('created_at', '>=', Carbon::parse($request->query('date_from'))->startOfDay())));
        }
        if (filled($request->query('date_to'))) {
            $query->where(fn ($q) => $q->where('searched_at', '<=', Carbon::parse($request->query('date_to'))->endOfDay())
                ->orWhere(fn ($q) => $q->whereNull('searched_at')->where('created_at', '<=', Carbon::parse($request->query('date_to'))->endOfDay())));
        }
        if (filled($request->query('member'))) {
            $query->whereHas('keyword', fn ($q) => $q->where('user_id', (int) $request->query('member')));
        }

        return $query;
    }

    private function pageSize(Request $request): int
    {
        return in_array((int) $request->query('per_page'), self::PAGE_SIZES, true) ? (int) $request->query('per_page') : 100;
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
        $lines = array_values(array_unique(array_filter(array_map([Keyword::class, 'clean'], preg_split('/[\r\n]+/', $v['keywords'])), fn ($k) => $k !== '')));
        // One moment for the whole paste: that is what groups them into a batch.
        $options = [
            'urgent' => (bool) ($v['urgent'] ?? false), 'language' => $v['language'] ?? null, 'country' => $v['country'] ?? null,
            'max_pages' => $v['max_pages'] ?? null, 'map_search' => (bool) ($v['map_search'] ?? false),
            'user_id' => $request->user()->id, 'created_at' => now(), 'updated_at' => now(),
        ];
        $added = 0;
        foreach (array_slice($lines, 0, 3000) as $line) {
            $keyword = Keyword::firstOrCreate(['keyword' => $line], $options);
            if ($keyword->wasRecentlyCreated) {
                $keyword->runs()->create(['created_at' => $options['created_at']]);
                $added++;
            }
        }
        $cut = count($lines) > 3000 ? ' Only the first 3,000 were read: add the other '.(count($lines) - 3000).' separately.' : '';

        return redirect()->route('keywords.index')->with('status', "{$added} keyword(s) added, ".(min(count($lines), 3000) - $added).' already there (searched or waiting).'.$cut);
    }

    /** Deletes runs (one, or the ticked ones); a keyword whose last run goes is deleted with it. A running search is kept. */
    public function destroy(Request $request, ?KeywordRun $run = null): JsonResponse|RedirectResponse
    {
        $ids = $run ? [$run->id] : $request->validate(['ids' => ['required', 'array', 'max:500'], 'ids.*' => ['integer']])['ids'];
        $runs = KeywordRun::whereIn('id', $ids)->where('status', '!=', 'searching')->get();
        KeywordRun::whereIn('id', $runs->pluck('id'))->delete();
        Keyword::whereIn('id', $runs->pluck('keyword_id'))->whereDoesntHave('runs')->delete();
        $message = $runs->count().' row(s) deleted.'.($runs->count() < count($ids) ? ' A search that is running was kept: stop it first.' : '');

        return $request->expectsJson() ? response()->json(['ok' => true, 'message' => $message]) : back()->with('status', $message);
    }

    /** Urgent keywords are listed and searched first. Takes run ids, like every other action on the page. */
    public function urgent(Request $request): JsonResponse
    {
        $v = $request->validate(['ids' => ['required', 'array', 'max:500'], 'ids.*' => ['integer'], 'urgent' => ['required', 'boolean']]);
        Keyword::whereIn('id', KeywordRun::whereIn('id', $v['ids'])->select('keyword_id'))->update(['urgent' => $v['urgent']]);

        return response()->json(['ok' => true]);
    }

    public function search(Request $request, Keyword $keyword): JsonResponse
    {
        // A finished search stays as history: searching again is a new row.
        $run = $keyword->latestRun;
        if (! $run || $run->status === 'done') {
            $run = $keyword->runs()->create();
        }
        $claimed = KeywordRun::whereKey($run->id)->where('status', '!=', 'searching')->update([
            'status' => 'searching', 'user_id' => $request->user()->id, 'started_at' => now(), 'duration_seconds' => null,
            'control' => null, 'control_at' => null, 'control_by' => null, 'control_note' => null, 'last_error' => null, 'updated_at' => now(),
        ]);
        if (! $claimed) {
            return response()->json(['ok' => false, 'error' => 'This keyword is already being searched. Stop it first if it is stuck.'], 409);
        }

        return response()->json([
            'ok' => true, 'keyword_id' => $keyword->id, 'run_id' => $run->id, 'keyword' => $keyword->keyword,
            'language' => $keyword->language, 'country' => $keyword->country, 'max_pages' => $keyword->max_pages,
            'map_search' => $keyword->map_search, 'ingest_url' => route('keywords.results', $run),
        ]);
    }

    /** Called by the extension with the member's session cookie and the page's CSRF token. */
    public function results(Request $request, KeywordRun $run): JsonResponse
    {
        // The extension posts again after a timeout or on Stop: a second copy must not reset the counts.
        if ($run->status === 'done') {
            return response()->json(['ok' => true, 'status' => 'done', 'report' => $run->ingest_report]);
        }
        $v = $request->validate([
            'domains' => ['array', 'max:5000'],
            'domains.*.domain' => ['required', 'string', 'max:255'],
            'domains.*.email' => ['nullable', 'string', 'max:500'],
            'error' => ['nullable', 'string', 'max:2000'],
        ]);
        if (filled($v['error'] ?? null)) {
            $run->update(['status' => 'error', 'control' => null, 'last_error' => mb_substr($v['error'], 0, 1000), 'duration_seconds' => $run->elapsed()]);

            return response()->json(['ok' => true, 'status' => 'error']);
        }
        $domains = $v['domains'] ?? [];
        try {
            $report = Ingest::run($domains, $run);
        } catch (Throwable $e) {
            report($e); // never leave the search "searching": Search again must stay possible
            $run->update(['status' => 'error', 'control' => null, 'duration_seconds' => $run->elapsed(), 'last_error' => 'Saving the results failed: '.mb_substr($e->getMessage(), 0, 300)]);

            return response()->json(['ok' => false, 'status' => 'error'], 500);
        }
        // Results that arrive after the page closed the search early still count: last_error is cleared.
        $run->update([
            'status' => 'done', 'control' => null, 'last_error' => null, 'searched_at' => now(), 'duration_seconds' => $run->elapsed(),
            'results_count' => count($domains), 'added_count' => $report['added'], 'ingest_report' => $report,
        ]);

        return response()->json(['ok' => true, 'status' => 'done', 'report' => $report]);
    }

    public function control(Request $request, KeywordRun $run): JsonResponse
    {
        $v = $request->validate(['action' => ['required', 'in:pause,resume,stop,abort'], 'reason' => ['nullable', 'string', 'max:190']]);
        if ($run->status !== 'searching') {
            return response()->json(['ok' => false, 'error' => 'This search is not running any more.'] + $this->runState($run), 409);
        }
        $who = $request->user()->name;
        match (true) {
            $v['action'] === 'pause' && $run->control !== 'stop' => $run->update(['control' => 'paused', 'control_by' => $who, 'control_note' => null, 'control_at' => now()]),
            $v['action'] === 'resume' && $run->control === 'paused' => $run->update(['control' => null, 'control_by' => $who, 'control_note' => null, 'control_at' => now()]),
            $v['action'] === 'stop' => $run->update(['control' => 'stop', 'control_by' => $who, 'control_note' => $v['reason'] ?? null, 'control_at' => now()]),
            $v['action'] === 'abort' => $this->closeAsStopped($run, $v['reason'] ?? null, $who),
            default => null,
        };

        return response()->json(['ok' => true] + $this->runState($run->fresh()));
    }

    public function state(Request $request): JsonResponse
    {
        $ids = array_slice(array_map('intval', (array) $request->query('ids', [])), 0, 200);
        $runs = KeywordRun::whereIn('id', $ids)->get()->map(function (KeywordRun $run) {
            if ($run->status === 'searching' && $run->control === 'stop' && $run->control_at?->lt(now()->subSeconds(self::STOP_GRACE_SECONDS))) {
                $this->closeAsStopped($run, $run->control_note, $run->control_by);
                $run->refresh();
            }

            return $this->runState($run);
        });

        return response()->json(['runs' => $runs]);
    }

    /** Only a run still "searching" is closed: results that came in meanwhile are never overwritten. */
    private function closeAsStopped(KeywordRun $run, ?string $note, ?string $who): void
    {
        KeywordRun::whereKey($run->id)->where('status', 'searching')->update([
            'status' => 'error', 'control' => null, 'duration_seconds' => $run->elapsed(), 'updated_at' => now(),
            'last_error' => filled($note) ? $note : 'Stopped by '.($who ?: 'a user').'.',
        ]);
    }

    private function runState(KeywordRun $run): array
    {
        return ['id' => $run->id, 'status' => $run->status, 'control' => $run->status === 'searching' ? $run->control : null, 'by' => $run->control_by, 'note' => $run->control_note];
    }
}
