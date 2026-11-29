<?php

namespace App\Http\Controllers;

use App\Enums\MessageStatus;
use App\Models\Message;
use Illuminate\Http\Request;
use App\Sequence\Sender;
use Illuminate\Http\RedirectResponse;
use InvalidArgumentException;

/** Retry and Mark as sent for a sequence email that failed or whose outcome is unclear. */
class MessageController extends Controller
{
    public function retry(Message $message, Sender $sender): RedirectResponse
    {
        try {
            $sender->retry($message);
        } catch (InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('status', "Email {$message->step} to {$message->lead->email} will be sent again within a few minutes.");
    }

    /** Text typed for this lead only, used instead of the department's template for this one email. */
    public function updateText(Request $request, Message $message): RedirectResponse
    {
        if ($message->step === null || $message->status !== MessageStatus::Scheduled) {
            return back()->with('error', 'Only an email that has not been sent yet can be edited.');
        }
        $v = $request->validate([
            'subject' => [$message->step === 1 ? 'required' : 'nullable', 'string', 'max:200', 'not_regex:/[\r\n]/'],
            'body' => ['required', 'string', 'max:20000', 'not_regex:/\A\s*\z/'],
        ], ['subject.not_regex' => 'The subject must be on one line.', 'body.not_regex' => 'The text cannot be empty.']);

        $message->update([
            'override_subject' => $message->step === 1 ? trim($v['subject']) : null,
            'override_body' => rtrim($v['body']),
        ]);

        return redirect()->route('leads.show', $message->lead_id)->with('status', "Email {$message->step} changed for {$message->lead->email} only.");
    }

    public function resetText(Message $message): RedirectResponse
    {
        if ($message->status === MessageStatus::Scheduled) {
            $message->update(['override_subject' => null, 'override_body' => null]);
        }

        return redirect()->route('leads.show', $message->lead_id)->with('status', "Email {$message->step} uses the department's text again.");
    }

    public function markSent(Message $message, Sender $sender): RedirectResponse
    {
        try {
            $sender->markSent($message);
        } catch (InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('status', "Email {$message->step} to {$message->lead->email} is marked as sent.");
    }
}
