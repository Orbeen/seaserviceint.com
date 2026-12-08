<?php

namespace App\Http\Controllers;

use App\Enums\LeadStatus;
use App\Leads\CreateVesselCall;
use App\Leads\ImportLeads;
use App\Leads\VesselSheet;
use App\Models\Department;
use App\Models\Lead;
use App\Models\Mailbox;
use App\Models\VesselCall;
use App\Sequence\Sender;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class LeadController extends Controller
{
    public function index(Request $request): View
    {
        $status = LeadStatus::tryFrom((string) $request->query('status'));
        $eta = (string) $request->query('eta');
        $q = trim((string) $request->query('q'));
        $like = '%'.addcslashes($q, '%_\\').'%';
        $contacts = ['department', 'mailbox', 'messages' => fn ($m) => $m->whereNotNull('step')->orderBy('step')];
        $phase = Lead::phaseFilter($request->query('phase'));
        $view = $request->query('view') === 'companies' ? 'companies' : 'vessels';
        // The Vessels tab shows Main Contacts; the Dept Wise sheet's contacts are on the Companies tab.
        $matching = fn ($leads) => $leads->where('dept_wise', false)->when($status, fn ($l) => $l->where('status', $status->value))->inDepartment($request->query('department'));

        $calls = VesselCall::query()
            ->when($q !== '', fn ($c) => $c->where(fn ($w) => $w->where('vessel', 'like', $like)->orWhere('company', 'like', $like)
                ->orWhereHas('leads', fn ($l) => $l->where('email', 'like', $like))))
            ->whereHas('leads', $matching)
            ->when($eta === '' || $eta === 'week', fn ($c) => $c->where('eta', '>=', today()))
            ->when($eta === 'week', fn ($c) => $c->where('eta', '<', today()->addDays(8)))
            ->when($eta === 'passed', fn ($c) => $c->where('eta', '<', today()))
            ->when($phase === 2 || $view === 'companies', fn ($c) => $c->whereRaw('1 = 0')) // vessels are Phase 1 only
            ->with(['leads' => fn ($l) => $l->where('dept_wise', false)->with($contacts)->orderBy('id')])
            ->orderBy('eta', in_array($eta, ['passed', 'all'], true) ? 'desc' : 'asc')
            ->paginate(50)
            ->withQueryString();

        // "2nd time": earlier arrivals of the same vessel, for the calls on this page only.
        $earlier = VesselCall::whereIn('vessel_key', $calls->pluck('vessel_key')->unique())->get(['vessel_key', 'eta'])->groupBy('vessel_key');
        $visits = $calls->mapWithKeys(fn ($call) => [$call->id => 1 + $earlier[$call->vessel_key]->filter(fn ($e) => $e->eta->lt($call->eta))->count()]);

        return view('leads.index', [
            'calls' => $calls,
            'visits' => $visits,
            'view' => $view,
            // The Dept Wise sheet's contacts, grouped by company, then department.
            'companies' => $view !== 'companies' ? null : $this->filtered($request)->where('dept_wise', true)->where('status', '!=', LeadStatus::Manual->value)
                ->when($q !== '', fn ($l) => $l->where(fn ($w) => $w->where('email', 'like', $like)->orWhere('company', 'like', $like)
                    ->orWhere('vessel', 'like', $like)->orWhere('department_label', 'like', $like)->orWhere('phone', 'like', $like)))
                ->reorder()->orderByRaw('company is null')->orderBy('company')->orderBy('department_id')->orderBy('email')
                ->with(['department', 'vesselCall', 'messages' => fn ($m) => $m->whereNotNull('step')->orderBy('step')])->paginate(50)->withQueryString(),
            // shortcut: the newest 100 only, no paging; these are custom emails and leads from before vessels
            'others' => $view === 'companies' ? collect() : $this->filtered($request)->whereNull('vessel_call_id')->where('status', '!=', LeadStatus::Manual->value)
                ->when($q !== '', fn ($l) => $l->where(fn ($w) => $w->where('email', 'like', $like)->orWhere('company', 'like', $like)->orWhere('vessel', 'like', $like)))
                ->with($contacts)->limit(100)->get(),
            'mailboxes' => Mailbox::orderBy('key')->get(),
            'status' => $status,
            'eta' => $eta,
            'phase' => $phase,
            'bounced' => $status === LeadStatus::Bounced ? Lead::where('status', $status->value)->inDepartment($request->query('department'))->count() : 0,
            // shortcut: the popup suggests the 500 newest addresses; any other one can still be typed
            'addresses' => Lead::whereNotNull('email')->where('status', '!=', LeadStatus::Manual->value)->latest('id')->limit(500)->pluck('email')->unique()->values(),
            'departments' => Department::orderBy('name')->get(),
        ]);
    }

    /** The "Add a vessel" form: one arrival with its contacts. */
    public function storeVessel(Request $request, CreateVesselCall $create): RedirectResponse
    {
        $data = $request->only('vessel', 'eta', 'company', 'country');
        $data['contacts'] = collect($request->input('contacts', []))
            ->filter(fn ($c) => is_array($c) && (filled($c['email'] ?? null) || filled($c['phone'] ?? null)))
            ->map(fn ($c) => array_map(fn ($v) => $v === '' ? null : $v, $c))->values()->all();
        $before = Lead::count();
        $call = $create->handle($data);
        $added = Lead::count() - $before;

        return redirect()->route('leads.index', ['q' => $call->vessel])
            ->with('status', "{$call->vessel}: {$added} ".Str::plural('contact', $added).' added.'.($added < count($data['contacts']) ? ' The rest were already there or unsubscribed earlier.' : ''));
    }

    /** The sheet upload: first a preview that saves nothing, then (confirm) the save. */
    public function import(Request $request, VesselSheet $sheet): RedirectResponse|View
    {
        $request->validate(['sheet' => ['nullable', 'file', 'max:5120'], 'text' => ['nullable', 'string', 'max:5000000']]);
        $text = $request->hasFile('sheet') ? (string) $request->file('sheet')->get() : (string) $request->input('text');
        if (! mb_check_encoding($text, 'UTF-8')) {
            $text = mb_convert_encoding($text, 'UTF-8', 'Windows-1252'); // a CSV saved by Excel
        }
        if (trim($text) === '') {
            return redirect()->route('leads.index')->with('error', 'Choose a CSV file or paste the rows first.');
        }
        $read = $sheet->read($text, $request->input('list'));
        if ($read['error'] !== null) {
            return redirect()->route('leads.index')->with('error', $read['error']);
        }
        if (! $request->boolean('confirm')) {
            return view('leads.import', ['read' => $read, 'text' => $text]);
        }
        try {
            $saved = $sheet->save($read);
        } catch (ValidationException $e) {
            // "Back" from here is this POST-only address, which opens as a 404.
            return redirect()->route('leads.index')->with('error', implode(' ', Arr::flatten($e->errors())));
        }

        return redirect()->route('leads.index')
            ->with('status', "{$saved['contacts']} ".Str::plural('contact', $saved['contacts'])." added for {$saved['vessels']} ".Str::plural('vessel', $saved['vessels']).'.'
                .($saved['updated'] ? " {$saved['updated']} ".Str::plural('contact', $saved['updated']).' already there got the details from the sheet.' : ''));
    }

    /** An empty sheet with the column titles and one example row. */
    public function template(): StreamedResponse
    {
        return response()->streamDownload(function () {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['ETA', 'Vessel', 'Company', 'Phone:', 'Country', 'Department All', 'Department', 'Contact', 'Email', 'Lisitng Date', 'Lisitng Note']);
            fputcsv($out, [now()->addDays(7)->format('Y-m-d 14:00'), 'EXAMPLE VESSEL', 'Example Shipping Ltd', '+30 210 000 0000', 'Greece', 'Port Operations', 'Operations Department', 'Mr Nikos', 'ops@example.com, ops2@example.com', now()->format('j-M-y'), 'Company website']);
            fclose($out);
        }, 'seaserve-leads-sample.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** A new ETA for an arrival; a later one restarts the sequences that stopped because the old ETA passed. */
    public function updateEta(Request $request, VesselCall $call): RedirectResponse
    {
        $eta = Carbon::parse($request->validate(['eta' => ['required', 'date']])['eta']);
        if (VesselCall::where('vessel_key', $call->vessel_key)->where('eta', $eta)->whereKeyNot($call->id)->exists()) {
            return back()->with('error', "{$call->vessel} already has an arrival with that ETA.");
        }
        $restarted = $call->moveEta($eta);

        return back()->with('status', "{$call->vessel}: ETA is now {$eta->format('j M Y, H:i')}."
            .($restarted ? " Emails restarted for {$restarted} ".Str::plural('contact', $restarted).'.' : '')
            .($call->etaPassed() ? ' That day is over, so no more emails go.' : ''));
    }

    /** The leads the page shows: newest first, with its status and department filters. */
    private function filtered(Request $request)
    {
        $status = LeadStatus::tryFrom((string) $request->query('status'));

        return Lead::query()
            ->when($status, fn ($q) => $q->where('status', $status->value))
            ->inDepartment($request->query('department'))
            ->when(Lead::phaseFilter($request->query('phase')), fn ($q, $phase) => $q->where('phase', $phase))
            ->latest('id');
    }

    /** The leads on the page (same filters) as a CSV file that Excel opens. */
    public function export(Request $request): StreamedResponse
    {
        $ids = $request->query('ids');
        $leads = $this->filtered($request)
            ->when(is_array($ids), fn ($q) => $q->whereIn('id', array_map('intval', array_filter($ids, fn ($id) => is_string($id) && ctype_digit($id)))))
            ->with(['mailbox', 'department', 'vesselCall', 'messages' => fn ($q) => $q->orderBy('id')]);
        $time = fn ($t) => $t?->format('Y-m-d H:i') ?? '';
        // A cell starting like a formula would run when opened in Excel (the text comes from pasted lists and replies).
        $cell = fn ($v) => preg_match('/^[=+\-@\t\r]/', (string) $v) ? "'".$v : (string) $v;

        return response()->streamDownload(function () use ($leads, $time, $cell) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['Email', 'Company', 'Contact', 'Vessel', 'Department', 'Send from', 'Status', 'Email 1 sent', 'Email 2 sent', 'Email 3 sent', 'Replied', 'Last reply', 'Added', 'ETA', 'Phone', 'Department as listed']);
            $leads->chunk(500, function ($chunk) use ($out, $time, $cell) {
                foreach ($chunk as $lead) {
                    $sent = fn (int $step) => $time($lead->messages->first(fn ($m) => $m->step === $step && $m->status->value === 'sent')?->sent_at);
                    $replies = $lead->messages->filter(fn ($m) => $m->direction === 'in' && ! $m->is_auto);
                    fputcsv($out, array_map($cell, [
                        $lead->email, $lead->company, $lead->name, $lead->vessel, $lead->department?->name ?? 'General', $lead->mailbox->address,
                        $lead->status->label(), $sent(1), $sent(2), $sent(3), $replies->isEmpty() ? 'No' : 'Yes',
                        strtok(trim((string) $replies->last()?->body), "\n") ?: '', $time($lead->created_at),
                        $time($lead->vesselCall?->eta), $lead->phone, $lead->department_label,
                    ]));
                }
            });
            fclose($out);
        }, 'leads-'.now()->format('Y-m-d').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** One lead: where each of its emails goes and what it says, with editing for the ones not sent yet. */
    public function show(Lead $lead, Sender $sender): View
    {
        $lead->load(['mailbox', 'department', 'sequenceDepartment']);
        $emails = $lead->messages()->with(['mailbox', 'lead'])->whereNotNull('step')->orderBy('step')->get()
            ->map(fn ($m) => ['message' => $m, 'preview' => $sender->preview($m)]);

        return view('leads.show', ['lead' => $lead, 'emails' => $emails]);
    }

    /** The older paste box (email, company, ...), no longer on the page: these leads have no vessel and no ETA. */
    public function store(Request $request, ImportLeads $import): RedirectResponse
    {
        $phase = (int) ($request->validate(['phase' => ['nullable', Rule::in(array_keys(Lead::PHASES))]])['phase'] ?? 1) ?: 1;
        $start = $request->validate(['start_at' => ['nullable', 'date_format:Y-m-d\TH:i', 'after:now', 'before:'.now()->addDays(60)->toDateTimeString()]], [
            'start_at.after' => 'Pick a start time later than now.',
            'start_at.before' => 'Pick a start time within the next 60 days.',
            'start_at.date_format' => 'Pick a date and a time for the start.',
        ])['start_at'] ?? null;
        $start = $start ? Carbon::createFromFormat('Y-m-d\TH:i', $start) : null; // the app's time zone: Bangladesh

        // One list at a time: two submits at once (a double click) would both pass the "already a lead" check.
        $leads = Cache::lock('add-leads', 120)->get(fn () => $import->handle((string) $request->input('leads'), $start, $phase));
        if ($leads === false) {
            throw ValidationException::withMessages(['leads' => ['This list is already being added. Wait a moment and look at the list below.']]);
        }
        $leads->load(['mailbox', 'sequenceDepartment']);
        $perMailbox = $leads->countBy(fn ($lead) => $lead->mailbox->label());
        $parts = collect(['Gmail', 'Office', 'Agency'])->filter(fn ($l) => $perMailbox->has($l))->map(fn ($l) => "{$perMailbox[$l]} {$l}");

        return redirect()->route('leads.index', $phase === 2 ? ['phase' => 2] : [])
            ->with('status', $leads->count().' '.Str::plural('lead', $leads->count()).' added: '.$parts->implode(', ').'.'.($phase === 2 ? ' They get the Phase 2 emails.' : $this->sets($leads))
                .($start ? ' The first email goes from '.$start->format('j M, H:i').'.' : ''));
    }

    /** " Emails: Operations 5, General 7." when the paste had departments, so a department that fell back to General shows. */
    private function sets($leads): string
    {
        if ($leads->whereNotNull('department_id')->isEmpty()) {
            return '';
        }
        $counts = $leads->countBy(fn ($lead) => $lead->sequenceDepartment?->name ?? 'General')
            ->sortKeysUsing(fn ($a, $b) => ($a === 'General') <=> ($b === 'General') ?: strcmp($a, $b));

        return ' Emails: '.$counts->map(fn ($n, $name) => "{$name} {$n}")->implode(', ').'.';
    }

    /**
     * Only bounced leads can be deleted: their address does not work, so nothing is lost. Emails go with them.
     * A lead emailed today stays until tomorrow, because the daily limit counts today's email rows.
     * The address stays blocked, so pasting the same list again does not bring it back.
     */
    public function destroy(Lead $lead): RedirectResponse
    {
        if ($lead->status !== LeadStatus::Bounced) {
            return back()->with('error', 'Only a bounced lead can be deleted.');
        }
        if ($this->deleteBounced(Lead::whereKey($lead->id)) === 0) {
            return back()->with('error', "{$lead->email} was emailed today. It can be deleted tomorrow.");
        }

        return back()->with('status', "{$lead->email} deleted.");
    }

    public function destroyBounced(Request $request): RedirectResponse
    {
        $department = $request->input('department');
        $bounced = fn () => Lead::where('status', LeadStatus::Bounced->value)->inDepartment($department);
        $n = $this->deleteBounced($bounced());
        $kept = $bounced()->count();

        return redirect()->route('leads.index', array_filter(['status' => 'bounced', 'department' => $department]))
            ->with('status', $n.' bounced '.Str::plural('lead', $n).' deleted.'.($kept ? " {$kept} emailed today can be deleted tomorrow." : ''));
    }

    /** @return int how many of these leads were deleted (the ones not emailed today) */
    private function deleteBounced($leads): int
    {
        $leads->where('status', LeadStatus::Bounced->value)
            ->whereDoesntHave('messages', fn ($q) => $q->whereNotNull('step')->where('claimed_at', '>=', today()));

        return DB::transaction(function () use ($leads) {
            DB::table('blocked_addresses')->insertOrIgnore($leads->pluck('email')->unique()->map(fn ($email) => ['email' => $email])->values()->all());

            return $leads->delete();
        });
    }

    /** The Edit popup on Leads. The email cannot change: the emails sent and the replies belong to it. */
    public function updateContact(Request $request, Lead $lead): RedirectResponse
    {
        $request->merge(['website' => Lead::website($request->input('website'))]);
        $oneLine = 'not_regex:/[\r\n]/';
        $valid = $request->validateWithBag('contact', [
            'name' => ['nullable', 'string', 'max:100', $oneLine],
            'company' => ['nullable', 'string', 'max:150', $oneLine],
            'company_imo' => ['nullable', 'string', 'regex:/^\d{1,20}$/'],
            'phone' => [Rule::requiredIf($lead->email === null), 'nullable', 'string', 'max:1000'],
            'address' => ['nullable', 'string', 'max:500'],
            'website' => ['nullable', 'url:http,https', 'max:255'],
            'country' => ['nullable', 'string', 'max:100', $oneLine],
        ], [
            'company_imo.regex' => 'The company IMO number is digits only.',
            'phone.required' => 'This contact has no email, so it needs a phone number.',
        ]);
        $lead->update(Arr::only($valid, ['name', 'company', 'company_imo', 'phone', 'address', 'website', 'country']) + ['whatsapp' => $request->boolean('whatsapp')]);

        return back()->with('status', ($lead->email ?? $lead->phone).' saved.');
    }

    public function stop(Lead $lead): RedirectResponse
    {
        if ($lead->status !== LeadStatus::Active) {
            return back()->with('error', 'This lead is not active.');
        }
        $lead->halt(LeadStatus::Stopped);

        return back()->with('status', "No more emails will go to {$lead->email}.");
    }
}
