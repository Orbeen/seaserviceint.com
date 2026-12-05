<?php

namespace App\Http\Controllers;

use App\Analyzer\Ingest;
use App\Leads\CreateLead;
use App\Leads\MailboxPicker;
use App\Models\Department;
use App\Models\SequenceStep;
use App\Models\Setting;
use App\Models\Site;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/** The websites found. Nothing is emailed until a person ticks a kept site and adds it to Leads. */
class AnalyzerController extends Controller
{
    public function index(Request $request): View
    {
        $status = array_key_exists((string) $request->query('status'), Site::STATUSES) ? (string) $request->query('status') : 'kept';

        return view('analyzer.index', [
            'status' => $status,
            'counts' => Site::selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status'),
            'sites' => Site::with('keyword')->where('status', $status)->latest('id')->paginate(50)->withQueryString(),
            'departments' => Department::orderBy('name')->get(),
            'setup' => array_filter([
                blank(config('services.site_quality.url')) || blank(config('services.site_quality.key')) ? 'The website checker is not set up: add SITE_QUALITY_API_URL and SITE_QUALITY_API_KEY to the .env file.' : null,
                Setting::lines('relevance_words') === [] ? 'No words are listed in Settings, Other settings, so no website is checked.' : null,
            ]),
        ]);
    }

    /** Pasted domains. */
    public function store(Request $request): RedirectResponse
    {
        $text = $request->validate(['domains' => ['required', 'string', 'max:100000']])['domains'];
        $rows = array_map(fn ($d) => ['domain' => $d], array_slice(preg_split('/[\s,;]+/', $text, -1, PREG_SPLIT_NO_EMPTY), 0, 2000));
        $added = Ingest::run($rows);

        return redirect()->route('analyzer.index', ['status' => 'pending'])
            ->with('status', "{$added} website(s) added, ".(count($rows) - $added).' skipped (not a website, blocked or already known).');
    }

    public function bulk(Request $request, CreateLead $create, MailboxPicker $picker): RedirectResponse
    {
        $v = $request->validate([
            'action' => ['required', 'in:add,dismiss,recheck,block'],
            'ids' => ['required', 'array', 'max:100'],
            'ids.*' => ['integer'],
            'company' => ['array'],
            'company.*' => ['nullable', 'string', 'max:150'],
            'department_id' => ['nullable', 'integer', 'exists:departments,id'],
        ], ['ids.required' => 'Tick at least one website.']);
        $sites = Site::whereIn('id', $v['ids'])->get();

        if ($v['action'] === 'add') {
            return $this->addLeads($sites->where('status', 'kept'), $v, $create, $picker);
        }
        $sites = $sites->where('status', '!=', 'added');
        if ($v['action'] === 'block') {
            Setting::updateOrCreate(['key' => 'blocked_domains'], ['value' => implode("\n", array_unique([...Setting::lines('blocked_domains'), ...$sites->pluck('domain')->all()]))]);
        }
        $sites->each->update($v['action'] === 'recheck' ? ['status' => 'pending', 'note' => null] : ['status' => 'dismissed']);

        return back()->with('status', $sites->count().' website(s) updated.');
    }

    private function addLeads(Collection $sites, array $v, CreateLead $create, MailboxPicker $picker): RedirectResponse
    {
        if (! SequenceStep::allReady()) {
            throw ValidationException::withMessages(['ids' => CreateLead::TEMPLATES_MISSING]);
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
                $create->save($check->validated() + ['department_id' => $departmentId, 'source' => 'search', 'phone' => $site->phone],
                    $own?->isConnected() ? $own : $picker->pick('both'));
                $site->update(['status' => 'added']);
            });
            $added++;
        }
        $redirect = back()->with('status', "{$added} lead(s) added. Hand-added leads are still sent first.");

        return $problems ? $redirect->with('error', implode(' | ', $problems)) : $redirect;
    }

    public function settings(Request $request): RedirectResponse
    {
        $v = $request->validate(['relevance_words' => ['nullable', 'string', 'max:5000'], 'blocked_domains' => ['nullable', 'string', 'max:50000']]);
        foreach (['relevance_words', 'blocked_domains'] as $key) {
            Setting::updateOrCreate(['key' => $key], ['value' => (string) ($v[$key] ?? '')]);
        }

        return redirect()->route('settings.other')->with('status', 'Analyzer lists saved.');
    }
}
