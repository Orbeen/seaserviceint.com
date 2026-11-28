<?php

namespace App\Http\Controllers;

use App\Enums\MessageStatus;
use App\Models\Department;
use App\Models\Lead;
use App\Models\Message;
use App\Replies\ManualReply;
use App\Transport\MailNotSent;
use App\Transport\MailOutcomeUnknown;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** The Replies tab: leads who answered (real replies only), the conversation, and the answer box. */
class ReplyController extends Controller
{
    public function index(Request $request): View
    {
        $real = fn ($q) => $q->where('direction', 'in')->where('is_auto', false);

        $leads = Lead::with(['mailbox', 'department'])
            ->whereHas('messages', $real)
            ->inDepartment($request->query('department'))
            ->withCount(['messages as unread_count' => fn ($q) => $real($q)->whereNull('read_at')])
            ->withMax(['messages as latest_reply_at' => $real], 'received_at')
            ->orderByDesc('unread_count')
            ->orderByDesc('latest_reply_at')
            ->paginate(50)
            ->withQueryString();

        $latest = Message::whereIn('lead_id', $leads->pluck('id'))->where('direction', 'in')->where('is_auto', false)
            ->orderBy('received_at')->orderBy('id')->get()->keyBy('lead_id');

        return view('replies.index', ['leads' => $leads, 'latest' => $latest, 'departments' => Department::orderBy('name')->get()]);
    }

    public function show(Lead $lead): View
    {
        $lead->messages()->where('direction', 'in')->whereNull('read_at')->update(['read_at' => now()]);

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
}
