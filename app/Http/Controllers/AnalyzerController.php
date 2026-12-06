<?php

namespace App\Http\Controllers;

use App\Analyzer\CheckSites;
use App\Analyzer\Ingest;
use App\Leads\CreateLead;
use App\Leads\MailboxPicker;
use App\Models\Department;
use App\Models\Lead;
use App\Models\SequenceStep;
use App\Models\Setting;
use App\Models\Site;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/** The websites found. Nothing is emailed until a person adds a site to Leads. */
class AnalyzerController extends Controller
{
    private const PAGE_SIZES = [25, 50, 100, 200];

    /** "Select every website these filters show" acts on at most this many at once. */
    private const ALL_LIMIT = 2000;

    public function index(Request $request): View
    {
        $status = array_key_exists((string) $request->query('status'), Site::STATUSES) ? (string) $request->query('status') : 'kept';
        $base = $this->filtered($request);
        $searched = Lead::where('source', 'search');
        $since = fn (Builder $q, string $column) => [
            (clone $q)->where($column, '>=', today())->count(), (clone $q)->where($column, '>=', now()->startOfMonth())->count(), (clone $q)->whereNotNull($column)->count(),
        ];
        $perPage = in_array((int) $request->query('per_page'), self::PAGE_SIZES, true) ? (int) $request->query('per_page') : 50;

        return view('analyzer.index', [
            'status' => $status,
            'counts' => (clone $base)->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status'),
            'sites' => (clone $base)->with('keyword', 'user')->where('status', $status)->latest('id')->paginate($perPage)->withQueryString(),
            'stats' => ['Websites found' => $since(Site::query(), 'created_at'), 'Checked' => $since(Site::query(), 'checked_at'), 'Added to Leads' => $since($searched, 'created_at')],
            'departments' => Department::orderBy('name')->get(),
            'users' => User::orderBy('name')->get(['id', 'name']),
            'pageSizes' => self::PAGE_SIZES,
            'allLimit' => self::ALL_LIMIT,
            'setup' => array_filter([
                blank(config('services.site_quality.url')) || blank(config('services.site_quality.key')) ? 'The website checker is not set up: add SITE_QUALITY_API_URL and SITE_QUALITY_API_KEY to the .env file.' : null,
                Setting::lines('relevance_words') === [] ? 'No words are listed in Settings, Other settings, so no website is checked.' : null,
            ]),
        ]);
    }

    /** Website or email text, found between two days, by one search, by one person. Reads the query or a bulk form's copy of it. */
    private function filtered(Request $request): Builder
    {
        $request->validate(['date_from' => ['nullable', 'date'], 'date_to' => ['nullable', 'date'], 'q' => ['nullable', 'string', 'max:191']]);
        $q = trim((string) $request->input('q'));

        return Site::query()
            ->when($q !== '', fn ($s) => $s->where(fn ($s) => $s->where('domain', 'like', "%{$q}%")->orWhere('email', 'like', "%{$q}%")->orWhere('company', 'like', "%{$q}%")))
            ->when($request->input('date_from'), fn ($s, $d) => $s->where('created_at', '>=', Carbon::parse($d)->startOfDay()))
            ->when($request->input('date_to'), fn ($s, $d) => $s->where('created_at', '<=', Carbon::parse($d)->endOfDay()))
            ->when($request->integer('run'), fn ($s, $run) => $s->where('keyword_run_id', $run))
            ->when($request->integer('member'), fn ($s, $user) => $s->where('user_id', $user));
    }

    /** Pasted domains. */
    public function store(Request $request): RedirectResponse
    {
        $text = $request->validate(['domains' => ['required', 'string', 'max:100000']])['domains'];
        $rows = array_map(fn ($d) => ['domain' => $d], array_slice(preg_split('/[\s,;]+/', $text, -1, PREG_SPLIT_NO_EMPTY), 0, 2000));

        return redirect()->route('analyzer.index', ['status' => 'pending'])->with('status', Ingest::summary(Ingest::run($rows, null, $request->user()->id)));
    }

    public function bulk(Request $request, CreateLead $create, MailboxPicker $picker): RedirectResponse
    {
        $v = $request->validate([
            'action' => ['required', 'in:add,dismiss,recheck,block'],
            'all' => ['nullable', 'boolean'],
            'status' => ['nullable', 'string'],
            'ids' => ['required_without:all', 'array', 'max:500'],
            'ids.*' => ['integer'],
            'company' => ['array'],
            'company.*' => ['nullable', 'string', 'max:150'],
            'department_id' => ['nullable', 'integer', 'exists:departments,id'],
            'reason' => ['nullable', 'string', 'max:190'],
        ], ['ids.required_without' => 'Tick at least one website.']);
        $sites = ($v['all'] ?? false)
            ? $this->filtered($request)->where('status', (string) ($v['status'] ?? ''))->orderBy('id')->limit(self::ALL_LIMIT)->get()
            : Site::whereIn('id', $v['ids'])->get();

        if ($v['action'] === 'add') {
            return $this->addLeads($sites->where('status', 'kept'), $v, $create, $picker);
        }
        $sites = $sites->where('status', '!=', 'added');
        if ($v['action'] === 'block') {
            $this->block($sites->pluck('domain')->all());
        }
        $sites->each->update(match ($v['action']) {
            'recheck' => ['status' => 'pending', 'note' => null],
            'block' => ['status' => 'dismissed', 'note' => 'Blocked'.(filled($v['reason'] ?? null) ? ': '.$v['reason'] : '.')],
            default => ['status' => 'dismissed'],
        });

        return back()->with('status', $sites->count().' website(s) updated.');
    }

    /** The edit box of one row: correct what the checker found, and optionally add it to Leads straight away. */
    public function update(Request $request, Site $site, CreateLead $create, MailboxPicker $picker): RedirectResponse
    {
        $v = $request->validate([
            'email' => ['nullable', 'email', 'max:255'],
            'company' => ['nullable', 'string', 'max:150'],
            'phone' => ['nullable', 'string', 'max:500'],
            'facebook' => ['nullable', 'string', 'max:500'],
            'linkedin' => ['nullable', 'string', 'max:500'],
            'youtube' => ['nullable', 'string', 'max:500'],
            'contact_form' => ['nullable', 'string', 'max:500'],
            'note' => ['nullable', 'string', 'max:500'],
            'add' => ['nullable', 'boolean'],
            'department_id' => ['nullable', 'integer', 'exists:departments,id'],
        ]);
        abort_if($site->status === 'added', 422, 'This website is already a lead.');
        $site->update(collect($v)->only(['email', 'company', 'phone', 'facebook', 'linkedin', 'youtube', 'contact_form', 'note'])->map(fn ($x) => filled($x) ? trim($x) : null)->all());
        if (! ($v['add'] ?? false)) {
            return back()->with('status', $site->domain.' saved.');
        }

        // Only the department: the company typed here is already saved on the site.
        return $this->addLeads(collect([$site]), ['department_id' => $v['department_id'] ?? null], $create, $picker);
    }

    private function addLeads(Collection $sites, array $v, CreateLead $create, MailboxPicker $picker): RedirectResponse
    {
        if (! SequenceStep::allReady(null, 2)) {
            throw ValidationException::withMessages(['ids' => CreateLead::templatesMissing(2)]);
        }
        $departmentId = isset($v['department_id']) ? (int) $v['department_id'] : null;
        $own = $departmentId ? Department::find($departmentId)?->mailbox : null;
        $added = 0;
        $problems = [];
        foreach ($sites as $site) {
            $data = ['email' => $site->email, 'company' => trim((string) ($v['company'][$site->id] ?? '')) ?: $site->companyGuess(), 'send_choice' => 'both'];
            $check = CreateLead::validator($data, companyRequired: true);
            if ($check->fails()) {
                $problems[] = $site->domain.': '.$check->errors()->first();

                continue;
            }
            DB::transaction(function () use ($create, $picker, $own, $check, $departmentId, $site) {
                $create->save($check->validated() + ['department_id' => $departmentId, 'source' => 'search', 'phase' => 2, 'phone' => $site->phone],
                    $own?->isConnected() ? $own : $picker->pick('both'));
                $site->update(['status' => 'added']);
            });
            $added++;
        }
        $redirect = back()->with('status', "{$added} lead(s) added. Hand-added leads are still sent first.");

        return $problems ? $redirect->with('error', implode(' | ', $problems)) : $redirect;
    }

    private function block(array $domains): void
    {
        Setting::updateOrCreate(['key' => 'blocked_domains'], ['value' => implode("\n", array_unique([...Setting::lines('blocked_domains'), ...$domains]))]);
    }

    /** Check by List: where does each pasted website stand? Nothing is changed. */
    public function checkList(Request $request): View
    {
        $text = $request->validate(['domains' => ['required', 'string', 'max:100000']])['domains'];
        $blocked = Setting::lines('blocked_domains');
        $rows = collect(preg_split('/[\s,;]+/', $text, -1, PREG_SPLIT_NO_EMPTY))->take(2000)->map(function (string $raw) use ($blocked) {
            $domain = Site::domainOf($raw);
            $site = $domain ? Site::firstWhere('domain', $domain) : null;

            return ['raw' => $raw, 'domain' => $domain, 'site' => $site, 'where' => match (true) {
                $domain === null => 'Not a website',
                $site !== null => Site::STATUSES[$site->status] ?? $site->status,
                Ingest::isBlocked($domain, $blocked) => 'Blocked',
                Lead::where('email', 'like', '%@'.$domain)->exists() => 'Already a lead',
                default => 'Not in Analyzer',
            }];
        });

        return view('analyzer.check', ['rows' => $rows, 'text' => $text]);
    }

    /**
     * Update by CSV: a header row with a Domain column, and any of Email, Phone, Company, Facebook, LinkedIn,
     * YouTube, Contact Form. Fills those fields on websites already in Analyzer; an email turns "No email" into "Ready to add".
     */
    public function csv(Request $request): RedirectResponse
    {
        $request->validate(['file' => ['required', 'file', 'max:5120', 'mimes:csv,txt']]);
        $handle = fopen($request->file('file')->getRealPath(), 'r');
        $head = array_map(fn ($h) => mb_strtolower(trim(preg_replace('/^\xEF\xBB\xBF/', '', (string) $h))), fgetcsv($handle) ?: []);
        $columns = ['email' => 'email', 'phone' => 'phone', 'company' => 'company', 'facebook' => 'facebook', 'linkedin' => 'linkedin', 'youtube' => 'youtube', 'contact form' => 'contact_form'];
        $domainAt = collect(['domain', 'website', 'site', 'url'])->map(fn ($h) => array_search($h, $head, true))->first(fn ($i) => $i !== false);
        if ($domainAt === null) {
            fclose($handle);
            throw ValidationException::withMessages(['file' => 'The first row must name the columns, one of them Domain (or Website).']);
        }
        $counts = ['updated' => 0, 'unknown' => 0, 'bad email' => 0];
        for ($line = 0; $line < 5000 && ($row = fgetcsv($handle)) !== false; $line++) {
            $site = ($domain = Site::domainOf((string) ($row[$domainAt] ?? ''))) ? Site::firstWhere('domain', $domain) : null;
            if (! $site || $site->status === 'added') {
                $counts['unknown'] += $domain ? 1 : 0;

                continue;
            }
            $changes = [];
            foreach ($columns as $header => $field) {
                $at = array_search($header, $head, true);
                if ($at !== false && filled($value = trim((string) ($row[$at] ?? '')))) {
                    $changes[$field] = mb_substr($value, 0, $field === 'company' ? 150 : 500);
                }
            }
            if (isset($changes['email']) && ! ($changes['email'] = CheckSites::email($changes['email']))) {
                $counts['bad email']++;
                unset($changes['email']);
            }
            if (isset($changes['email']) && $site->status === 'no_email') {
                $changes += ['status' => 'kept', 'note' => 'Email from an uploaded file.'];
            }
            if ($changes) {
                $site->update($changes);
                $counts['updated']++;
            }
        }
        fclose($handle);

        return back()->with('status', "{$counts['updated']} website(s) updated, {$counts['unknown']} not in Analyzer (or already leads), {$counts['bad email']} email(s) not valid.");
    }

    /** Analyzer KPI: per person, the websites found and what the checker made of them, for a day, a month or a range. */
    public function kpi(Request $request): View
    {
        $v = $request->validate(['view' => ['nullable', 'in:day,month,total'], 'day' => ['nullable', 'date'], 'month' => ['nullable', 'date_format:Y-m'], 'from' => ['nullable', 'date'], 'to' => ['nullable', 'date']]);
        $view = $v['view'] ?? 'day';
        [$from, $to] = match ($view) {
            'day' => [($d = Carbon::parse($v['day'] ?? today()))->copy()->startOfDay(), $d->copy()->endOfDay()],
            'month' => [($m = Carbon::parse(($v['month'] ?? now()->format('Y-m')).'-01'))->copy()->startOfMonth(), $m->copy()->endOfMonth()],
            'total' => [Carbon::parse($v['from'] ?? now()->subDays(29))->startOfDay(), Carbon::parse($v['to'] ?? today())->endOfDay()],
        };
        $found = Site::whereBetween('created_at', [$from, $to])->selectRaw('user_id, status, count(*) as n')->groupBy('user_id', 'status')->get()->groupBy('user_id');
        $checked = Site::whereBetween('checked_at', [$from, $to])->selectRaw('user_id, count(*) as n')->groupBy('user_id')->pluck('n', 'user_id');
        $names = User::whereIn('id', $found->keys()->merge($checked->keys())->filter())->pluck('name', 'id');
        $rows = $found->keys()->merge($checked->keys())->unique()->map(fn ($id) => [
            'name' => $names[$id] ?? 'Pasted or unknown',
            'found' => (int) $found->get($id, collect())->sum('n'),
            'checked' => (int) ($checked[$id] ?? 0),
            'statuses' => $found->get($id, collect())->pluck('n', 'status')->map(fn ($n) => (int) $n)->all(),
        ])->sortBy('name')->values();

        return view('analyzer.kpi', ['view' => $view, 'from' => $from, 'to' => $to, 'rows' => $rows]);
    }

    public function settings(Request $request): RedirectResponse
    {
        $v = $request->validate([
            'relevance_words' => ['nullable', 'string', 'max:5000'], 'blocked_domains' => ['nullable', 'string', 'max:50000'],
            'checker_batch' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);
        foreach (['relevance_words', 'blocked_domains', 'checker_batch'] as $key) {
            Setting::updateOrCreate(['key' => $key], ['value' => (string) ($v[$key] ?? '')]);
        }

        return redirect()->route('settings.other')->with('status', 'Analyzer settings saved.');
    }
}
