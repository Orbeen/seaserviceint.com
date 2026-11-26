<?php

namespace App\Http\Controllers;

use App\Leads\CreateLead;
use App\Models\Lead;
use App\Models\Mailbox;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class LeadController extends Controller
{
    public function index(): View
    {
        return view('leads.index', [
            'leads' => Lead::with('mailbox')->latest('id')->paginate(50),
            'mailboxes' => Mailbox::orderBy('key')->get(),
        ]);
    }

    public function store(Request $request, CreateLead $create): RedirectResponse
    {
        $lead = $create->handle($request->only('email', 'name', 'company', 'send_choice'));

        return redirect()->route('leads.index')
            ->with('status', "Lead added. The first email goes from {$lead->mailbox->label()} within a few minutes.");
    }
}
