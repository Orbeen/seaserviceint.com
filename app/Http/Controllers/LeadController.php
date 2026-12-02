<?php

namespace App\Http\Controllers;

use App\Enums\LeadStatus;
use App\Leads\ImportLeads;
use App\Models\Department;
use App\Models\Lead;
use App\Models\Mailbox;
use App\Sequence\Sender;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class LeadController extends Controller
{
    public function index(Request $request): View
    {
        $status = LeadStatus::tryFrom((string) $request->query('status'));

        return view('leads.index', [
            'leads' => $this->filtered($request)
                ->with(['mailbox', 'department', 'messages' => fn ($q) => $q->whereNotNull('step')->orderBy('step')])
                ->paginate(50)
                ->withQueryString(),
            'mailboxes' => Mailbox::orderBy('key')->get(),
            'status' => $status,
            'departments' => Department::orderBy('name')->get(),
        ]);
    }

    /** The leads the page shows: newest first, with its status and department filters. */
    private function filtered(Request $request)
    {
        $status = LeadStatus::tryFrom((string) $request->query('status'));

        return Lead::query()
            ->when($status, fn ($q) => $q->where('status', $status->value))
            ->inDepartment($request->query('department'))
            ->latest('id');
    }

    /** The leads on the page (same filters) as a CSV file that Excel opens. */
    public function export(Request $request): StreamedResponse
    {
        $ids = $request->query('ids');
        $leads = $this->filtered($request)
            ->when(is_array($ids), fn ($q) => $q->whereIn('id', array_map('intval', array_filter($ids, fn ($id) => is_string($id) && ctype_digit($id)))))
            ->with(['mailbox', 'department', 'messages' => fn ($q) => $q->orderBy('id')]);
        $time = fn ($t) => $t?->format('Y-m-d H:i') ?? '';
        // A cell starting like a formula would run when opened in Excel (the text comes from pasted lists and replies).
        $cell = fn ($v) => preg_match('/^[=+\-@\t\r]/', (string) $v) ? "'".$v : (string) $v;

        return response()->streamDownload(function () use ($leads, $time, $cell) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['Email', 'Company', 'Contact', 'Vessel', 'Department', 'Send from', 'Status', 'Email 1 sent', 'Email 2 sent', 'Email 3 sent', 'Replied', 'Last reply', 'Added']);
            $leads->chunk(500, function ($chunk) use ($out, $time, $cell) {
                foreach ($chunk as $lead) {
                    $sent = fn (int $step) => $time($lead->messages->first(fn ($m) => $m->step === $step && $m->status->value === 'sent')?->sent_at);
                    $replies = $lead->messages->filter(fn ($m) => $m->direction === 'in' && ! $m->is_auto);
                    fputcsv($out, array_map($cell, [
                        $lead->email, $lead->company, $lead->name, $lead->vessel, $lead->department?->name, $lead->mailbox->address,
                        $lead->status->label(), $sent(1), $sent(2), $sent(3), $replies->isEmpty() ? 'No' : 'Yes',
                        strtok(trim((string) $replies->last()?->body), "\n") ?: '', $time($lead->created_at),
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

    public function store(Request $request, ImportLeads $import): RedirectResponse
    {
        $start = $request->validate(['start_at' => ['nullable', 'date_format:Y-m-d\TH:i', 'after:now', 'before:'.now()->addDays(60)->toDateTimeString()]], [
            'start_at.after' => 'Pick a start time later than now.',
            'start_at.before' => 'Pick a start time within the next 60 days.',
            'start_at.date_format' => 'Pick a date and a time for the start.',
        ])['start_at'] ?? null;
        $start = $start ? Carbon::createFromFormat('Y-m-d\TH:i', $start) : null; // the app's time zone: Bangladesh

        // One list at a time: two submits at once (a double click) would both pass the "already a lead" check.
        $leads = Cache::lock('add-leads', 120)->get(fn () => $import->handle((string) $request->input('leads'), $start));
        if ($leads === false) {
            throw ValidationException::withMessages(['leads' => ['This list is already being added. Wait a moment and look at the list below.']]);
        }
        $leads->load(['mailbox', 'sequenceDepartment']);
        $perMailbox = $leads->countBy(fn ($lead) => $lead->mailbox->label());
        $parts = collect(['Gmail', 'Office', 'Agency'])->filter(fn ($l) => $perMailbox->has($l))->map(fn ($l) => "{$perMailbox[$l]} {$l}");

        return redirect()->route('leads.index')
            ->with('status', $leads->count().' '.Str::plural('lead', $leads->count()).' added: '.$parts->implode(', ').'.'.$this->sets($leads)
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

    public function stop(Lead $lead): RedirectResponse
    {
        if ($lead->status !== LeadStatus::Active) {
            return back()->with('error', 'This lead is not active.');
        }
        $lead->halt(LeadStatus::Stopped);

        return back()->with('status', "No more emails will go to {$lead->email}.");
    }
}
