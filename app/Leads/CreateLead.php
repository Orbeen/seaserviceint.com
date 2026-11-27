<?php

namespace App\Leads;

use App\Enums\LeadStatus;
use App\Enums\MessageStatus;
use App\Models\Lead;
use App\Models\Mailbox;
use App\Models\SequenceStep;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Validates and saves a new lead with its three scheduled emails. Subjects and
 * bodies are rendered at send time, so template edits reach unsent emails.
 * Steps 2 and 3 get a provisional due time; the sender sets the real one when
 * the previous step goes out.
 */
class CreateLead
{
    public function __construct(private MailboxPicker $picker) {}

    public function handle(array $data): Lead
    {
        $data['email'] = mb_strtolower(trim((string) ($data['email'] ?? '')));
        $oneLine = 'not_regex:/[\r\n]/';
        $ownAddresses = Mailbox::pluck('address')->map(fn ($a) => mb_strtolower($a))->all();

        $valid = Validator::make($data, [
            // "filter" too: the mail library refuses addresses PHP's filter refuses (john@gmailcom, user@localhost).
            'email' => ['required', 'email:rfc,filter', 'max:255', Rule::unique('leads', 'email'), Rule::notIn($ownAddresses)],
            'name' => ['nullable', 'string', 'max:100', $oneLine],
            'company' => ['nullable', 'string', 'max:150', $oneLine],
            'send_choice' => ['required', Rule::in(['office', 'agency', 'gmail', 'both'])],
        ], [
            'email.unique' => 'This email is already a lead.',
            'email.not_in' => 'This is one of our own mailboxes.',
            'name.not_regex' => 'The name must be on one line.',
            'company.not_regex' => 'The company must be on one line.',
        ])->validate();

        if (! SequenceStep::allReady()) {
            throw ValidationException::withMessages(['email' => 'Write the three emails in Settings first.']);
        }

        $mailbox = $this->picker->pick($valid['send_choice']);

        return DB::transaction(function () use ($valid, $mailbox) {
            $lead = Lead::create([
                'email' => $valid['email'],
                'name' => $valid['name'] ?? null,
                'company' => $valid['company'] ?? null,
                'send_choice' => $valid['send_choice'],
                'mailbox_id' => $mailbox->id,
                'status' => LeadStatus::Active,
                'unsubscribe_token' => Str::random(64),
            ]);

            foreach (SequenceStep::orderBy('position')->get() as $step) {
                $lead->messages()->create([
                    'mailbox_id' => $mailbox->id,
                    'direction' => 'out',
                    'step' => $step->position,
                    'status' => MessageStatus::Scheduled,
                    'due_at' => now()->addDays($step->day_offset),
                ]);
            }

            return $lead;
        });
    }
}
