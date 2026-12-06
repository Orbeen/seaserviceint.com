<?php

namespace App\Http\Controllers;

use App\Enums\LeadStatus;
use App\Enums\MessageStatus;
use App\Models\Lead;
use App\Replies\ManualReply;
use App\Transport\MailNotSent;
use App\Transport\MailOutcomeUnknown;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** A conversation opened from the Inbox: our emails and their replies in order, and the answer box. */
class ReplyController extends Controller
{
    public function show(Lead $lead): View
    {
        $lead->messages()->where('direction', 'in')->whereNull('read_at')->update(['read_at' => now()]);

        $lead->load(['vesselCall', 'department', 'mailbox']);
        $messages = $lead->messages()->with('mailbox')
            ->where(fn ($q) => $q->where('direction', 'in')->orWhereIn('status', [MessageStatus::Sent->value, MessageStatus::Unknown->value, MessageStatus::Sending->value]))
            ->orderByRaw('COALESCE(sent_at, received_at, claimed_at, created_at)')->orderBy('id')
            ->get();

        return view('replies.show', ['lead' => $lead, 'messages' => $messages]);
    }

    public function store(Request $request, Lead $lead, ManualReply $reply): RedirectResponse
    {
        $body = $request->validate(['body' => ['required', 'string', 'max:20000']])['body'];

        try {
            $reply->send($lead, $body);
        } catch (MailNotSent $e) {
            return back()->withInput()->with('error', 'Not sent: '.$e->getMessage());
        } catch (MailOutcomeUnknown $e) {
            return back()->withInput()->with('error', 'The answer may have been sent ('.$e->getMessage().'). Check the Sent folder before sending it again.');
        }

        return redirect()->route('replies.show', $lead)->with('status', 'Answer sent.');
    }

    /** "Stop for good" on a reply that says no: the address is never emailed again, for any vessel. */
    public function unsubscribe(Lead $lead): RedirectResponse
    {
        if ($lead->status !== LeadStatus::Unsubscribed) {
            $lead->unsubscribe();
        }

        return redirect()->route('replies.show', $lead)->with('status', "{$lead->email} will not be emailed again.");
    }
}
