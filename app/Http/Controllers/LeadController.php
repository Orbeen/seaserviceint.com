<?php

namespace App\Http\Controllers;

use App\Enums\LeadStatus;
use App\Leads\CreateLead;
use App\Models\Lead;
use App\Models\Mailbox;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class LeadController extends Controller
{
    public function index(Request $request): View
    {
        $status = LeadStatus::tryFrom((string) $request->query('status'));

        return view('leads.index', [
            'leads' => Lead::with(['mailbox', 'messages' => fn ($q) => $q->whereNotNull('step')->orderBy('step')])
                ->when($status, fn ($q) => $q->where('status', $status->value))
                ->latest('id')
                ->paginate(50)
                ->withQueryString(),
            'mailboxes' => Mailbox::orderBy('key')->get(),
            'status' => $status,
        ]);
    }

    public function store(Request $request, CreateLead $create): RedirectResponse
    {
        $lead = $create->handle($request->only('email', 'name', 'company', 'send_choice'));

        return redirect()->route('leads.index')
            ->with('status', "Lead added. The first email goes from {$lead->mailbox->label()} within a few minutes.");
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
