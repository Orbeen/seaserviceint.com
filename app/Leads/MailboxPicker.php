<?php

namespace App\Leads;

use App\Models\Lead;
use App\Models\Mailbox;
use Illuminate\Validation\ValidationException;

/**
 * Chooses the mailbox for a new lead. "both" alternates: it takes the mailbox
 * the previous "both" lead did not get (Gmail first), or the only connected one.
 */
class MailboxPicker
{
    public function pick(string $choice): Mailbox
    {
        $connected = Mailbox::orderBy('key')->get()->filter->isConnected()->keyBy('key');

        if ($choice !== 'both') {
            return $connected->get($choice) ?? $this->fail();
        }
        if ($connected->isEmpty()) {
            $this->fail();
        }
        if ($connected->count() === 1) {
            return $connected->first();
        }

        $lastKey = Lead::where('send_choice', 'both')->latest('id')->first()?->mailbox?->key;

        return $lastKey === 'gmail' ? $connected['office'] : $connected['gmail'];
    }

    private function fail(): never
    {
        throw ValidationException::withMessages(['send_choice' => 'That mailbox is not connected yet.']);
    }
}
