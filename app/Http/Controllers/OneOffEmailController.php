<?php

namespace App\Http\Controllers;

use App\Leads\OneOffEmail;
use App\Models\Mailbox;
use App\Transport\MailNotSent;
use App\Transport\MailOutcomeUnknown;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class OneOffEmailController extends Controller
{
    public function store(Request $request, OneOffEmail $email): RedirectResponse
    {
        try {
            // The popup shows the mailbox choice only when more than one is connected.
            $message = $email->send($request->only('lead_id', 'to', 'company', 'department_id', 'subject', 'body')
                + ['mailbox' => $request->input('mailbox') ?? Mailbox::orderBy('key')->get()->first->isConnected()?->key]);
        } catch (MailNotSent $e) {
            return back()->withInput()->with('error', 'Not sent: '.$e->getMessage());
        } catch (MailOutcomeUnknown $e) {
            return back()->withInput()->with('error', 'The email may have been sent ('.$e->getMessage().'). Check the Sent folder before sending it again.');
        }

        return back()->with('status', "Sent to {$message->lead->email} from {$message->mailbox->label()}.");
    }
}
