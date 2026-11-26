<?php

namespace App\Http\Controllers;

use App\Models\Message;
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
