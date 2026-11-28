<?php

namespace App\Http\Controllers;

use App\Leads\OneOffEmail;
use App\Models\Department;
use App\Models\Mailbox;
use App\Transport\MailNotSent;
use App\Transport\MailOutcomeUnknown;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class OneOffEmailController extends Controller
{
    public function create(): View
    {
        return view('emails.create', [
            'mailboxes' => Mailbox::orderBy('key')->get()->filter->isConnected(),
            'departments' => Department::orderBy('name')->get(),
        ]);
    }

    public function store(Request $request, OneOffEmail $email): RedirectResponse
    {
        try {
            $message = $email->send($request->only('mailbox', 'to', 'company', 'department_id', 'subject', 'body'));
        } catch (MailNotSent $e) {
            return back()->withInput()->with('error', 'Not sent: '.$e->getMessage());
        } catch (MailOutcomeUnknown $e) {
            return back()->withInput()->with('error', 'The email may have been sent ('.$e->getMessage().'). Check the Sent folder before sending it again.');
        }

        return back()->with('status', "Sent to {$message->lead->email} from {$message->mailbox->label()}.");
    }
}
