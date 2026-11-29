<?php

namespace App\Http\Controllers;

use App\Enums\LeadStatus;
use App\Leads\ImportLeads;
use App\Models\Department;
use App\Models\Lead;
use App\Models\Mailbox;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\View\View;

class LeadController extends Controller
{
    public function index(Request $request): View
    {
        $status = LeadStatus::tryFrom((string) $request->query('status'));

        return view('leads.index', [
            'leads' => Lead::with(['mailbox', 'department', 'messages' => fn ($q) => $q->whereNotNull('step')->orderBy('step')])
                ->when($status, fn ($q) => $q->where('status', $status->value))
                ->inDepartment($request->query('department'))
                ->latest('id')
                ->paginate(50)
                ->withQueryString(),
            'mailboxes' => Mailbox::orderBy('key')->get(),
            'status' => $status,
            'departments' => Department::orderBy('name')->get(),
        ]);
    }

    /** One lead: where each of its emails goes and what it says, with editing for the ones not sent yet. */
    public function show(Lead $lead, \App\Sequence\Sender $sender): View
    {
        $lead->load(['mailbox', 'department', 'sequenceDepartment']);
        $emails = $lead->messages()->with(['mailbox', 'lead'])->whereNotNull('step')->orderBy('step')->get()
            ->map(fn ($m) => ['message' => $m, 'preview' => $sender->preview($m)]);

        return view('leads.show', ['lead' => $lead, 'emails' => $emails]);
    }

    public function store(Request $request, ImportLeads $import): RedirectResponse
    {
        $leads = $import->handle((string) $request->input('leads'))->load(['mailbox', 'sequenceDepartment']);
        $perMailbox = $leads->countBy(fn ($lead) => $lead->mailbox->label());
        $parts = collect(['Gmail', 'Office', 'Agency'])->filter(fn ($l) => $perMailbox->has($l))->map(fn ($l) => "{$perMailbox[$l]} {$l}");

        return redirect()->route('leads.index')
            ->with('status', $leads->count().' '.Str::plural('lead', $leads->count()).' added: '.$parts->implode(', ').'.'.$this->sets($leads));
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

    public function stop(Lead $lead): RedirectResponse
    {
        if ($lead->status !== LeadStatus::Active) {
            return back()->with('error', 'This lead is not active.');
        }
        $lead->halt(LeadStatus::Stopped);

        return back()->with('status', "No more emails will go to {$lead->email}.");
    }
}
