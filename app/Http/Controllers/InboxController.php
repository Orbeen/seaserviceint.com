<?php

namespace App\Http\Controllers;

use App\Models\Mailbox;
use App\Models\Message;
use App\Transport\Transports;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Throwable;

/** The Inbox tab: unread replies to our emails on top, then each mailbox's inbox read live (nothing stored, mail stays unread). */
class InboxController extends Controller
{
    public function home(): RedirectResponse
    {
        $first = Mailbox::orderBy('key')->get()->first->isConnected() ?? Mailbox::orderBy('key')->firstOrFail();

        return redirect()->route('inbox.index', $first->key);
    }

    public function index(Request $request, string $mailbox): View
    {
        $box = $this->mailbox($mailbox);
        $page = $request->query('page');
        $result = null;
        $error = null;
        if ($box->isConnected()) {
            try {
                $result = Transports::for($box)->inbox($box, is_string($page) ? $page : null);
            } catch (Throwable $e) {
                $error = 'Could not read the inbox: '.Str::limit($e->getMessage(), 300);
            }
        }

        $replies = fn () => Message::with(['lead.vesselCall', 'lead.department'])->where('direction', 'in')->where('is_auto', false);
        // Live rows that are stored replies open the conversation instead. Office ids are "folder:validity:uid" (the list is the INBOX folder only), Gmail ids are the id itself.
        $ids = array_column($result['mails'] ?? [], 'id');
        $threads = $ids === [] ? collect() : $replies()->where('mailbox_id', $box->id)
            ->where(fn ($q) => collect($ids)->each(fn ($id) => $q->orWhere('remote_id', $id)->orWhere('remote_id', 'like', 'INBOX:%:'.$id)))
            ->get()->keyBy(fn (Message $m) => Str::afterLast($m->remote_id, ':'));

        return view('inbox.index', [
            'mailbox' => $box, 'mailboxes' => Mailbox::orderBy('key')->get(), 'result' => $result, 'error' => $error, 'threads' => $threads,
            'unread' => $replies()->whereNull('read_at')->latest('received_at')->limit(200)->get(),
        ]);
    }

    public function show(string $mailbox, string $id): View
    {
        $box = $this->mailbox($mailbox);
        abort_unless($box->isConnected(), 404);
        try {
            $mail = Transports::for($box)->inboxMessage($box, $id);
        } catch (Throwable $e) {
            return view('inbox.show', ['mailbox' => $box, 'mail' => null, 'error' => 'Could not read this email: '.Str::limit($e->getMessage(), 300)]);
        }
        abort_if($mail === null, 404);

        return view('inbox.show', ['mailbox' => $box, 'mail' => $mail, 'error' => null]);
    }

    private function mailbox(string $key): Mailbox
    {
        return Mailbox::where('key', $key)->firstOrFail();
    }
}
