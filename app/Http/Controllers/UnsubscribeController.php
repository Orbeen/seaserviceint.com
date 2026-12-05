<?php

namespace App\Http\Controllers;

use App\Enums\LeadStatus;
use App\Models\Lead;
use Illuminate\View\View;

/**
 * The public link at the bottom of every sequence email. Opening it changes
 * nothing (mail scanners open links); the button, or a mail app's one-click
 * POST, unsubscribes. The page shows no personal data.
 */
class UnsubscribeController extends Controller
{
    public function show(string $token): View
    {
        $lead = $this->lead($token);

        return view('unsubscribe', ['token' => $token, 'done' => $lead->status === LeadStatus::Unsubscribed, 'justNow' => false]);
    }

    public function store(string $token): View
    {
        $lead = $this->lead($token);
        if ($lead->status !== LeadStatus::Unsubscribed) {
            $lead->unsubscribe(); // every vessel's lead of this address
        }

        return view('unsubscribe', ['token' => $token, 'done' => true, 'justNow' => true]);
    }

    private function lead(string $token): Lead
    {
        return Lead::where('unsubscribe_token', $token)->firstOrFail();
    }
}
