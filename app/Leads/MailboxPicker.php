<?php

namespace App\Leads;

use App\Models\Lead;
use App\Models\Mailbox;
use Illuminate\Validation\ValidationException;

/**
 * Chooses the mailbox for a new lead. "both" (shown as "All") takes turns over the
 * connected mailboxes: the one after the previous "both" lead's (Gmail first).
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
        $lastId = Lead::where('send_choice', 'both')->latest('id')->value('mailbox_id');
        $lastKey = $connected->firstWhere('id', $lastId)?->key;
        $keys = $connected->keys()->values();
        $last = $keys->search($lastKey);
        if ($last === false) {
            return $connected->get('gmail') ?? $connected->first();
        }

        return $connected[$keys[($last + 1) % $keys->count()]];
    }

    private function fail(): never
    {
        throw ValidationException::withMessages(['send_choice' => 'That mailbox is not connected yet.']);
    }
}
