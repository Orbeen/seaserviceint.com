<?php

namespace App\Http\Controllers;

use App\Models\Mailbox;
use App\Transport\Transports;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Throwable;

/** The Inbox tab: each mailbox's inbox, read live (nothing stored, mail stays unread). */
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

        return view('inbox.index', ['mailbox' => $box, 'mailboxes' => Mailbox::orderBy('key')->get(), 'result' => $result, 'error' => $error]);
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
