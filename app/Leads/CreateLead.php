<?php

namespace App\Leads;

use App\Enums\LeadStatus;
use App\Enums\MessageStatus;
use App\Models\Lead;
use App\Models\Mailbox;
use App\Models\SequenceStep;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;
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
    /** @var array<string, ?int> "phase:department id" (0 = none) => the set it gets */
    private array $sets = [];

    /** @var array<string, Collection> "phase:set" (0 = General) => its steps */
    private array $steps = [];

    /** @var ?array<string, int> addresses with a running searched sequence */
    private ?array $searched = null;

    public function __construct(private MailboxPicker $picker) {}

    public const TEMPLATES_MISSING = 'Write the three emails in Settings first.';

    /** The message when a phase's General emails are not written yet. */
    public static function templatesMissing(int $phase): string
    {
        return $phase === 2 ? 'Write the three Phase 2 emails in Settings first.' : self::TEMPLATES_MISSING;
    }

    public function handle(array $data): Lead
    {
        $data['email'] = mb_strtolower(trim((string) ($data['email'] ?? '')));
        $valid = self::validator($data)->validate();

        if (! SequenceStep::allReady(null, (int) ($valid['phase'] ?? 1))) {
            throw ValidationException::withMessages(['email' => self::templatesMissing((int) ($valid['phase'] ?? 1))]);
        }

        return DB::transaction(fn () => $this->save($valid, $this->picker->pick($valid['send_choice'])));
    }

    /** The rules for one lead; `email` must already be trimmed and lowercased. */
    public static function validator(array $data, bool $companyRequired = false, ?array $ownAddresses = null, ?array $blocked = null): \Illuminate\Validation\Validator
    {
        $oneLine = 'not_regex:/[\r\n]/';
        $ownAddresses ??= self::ownAddresses();

        return Validator::make($data, [
            // "filter" too: the mail library refuses addresses PHP's filter refuses (john@gmailcom, user@localhost).
            'email' => ['required', 'email:rfc,filter', 'max:255', Rule::notIn($ownAddresses), self::addressRule($data['vessel'] ?? null, $blocked)],
            'name' => ['nullable', 'string', 'max:100', $oneLine],
            'company' => [$companyRequired ? 'required' : 'nullable', 'string', 'max:150', $oneLine],
            'vessel' => ['nullable', 'string', 'max:150', $oneLine],
            'send_choice' => ['required', Rule::in(['office', 'agency', 'gmail', 'both'])],
            'phase' => ['sometimes', 'integer', Rule::in(array_keys(Lead::PHASES))],
        ], [
            'email.unique' => 'This email is already a lead.',
            'email.not_in' => 'This is one of our own mailboxes.',
            'name.not_regex' => 'The name must be on one line.',
            'company.not_regex' => 'The company must be on one line.',
            'vessel.not_regex' => 'The vessel name must be on one line.',
        ]);
    }

    /**
     * An address may be a lead once per vessel, and never again after it unsubscribed or bounced.
     */
    private static function addressRule(?string $vessel, ?array $blocked): \Closure
    {
        return function (string $attribute, mixed $email, \Closure $fail) use ($vessel, $blocked) {
            $leads = Lead::where('email', $email)->get(['status', 'vessel']);
            if ($leads->contains(fn ($l) => $l->status === LeadStatus::Unsubscribed)) {
                $fail("{$email} asked not to be emailed.");
            } elseif ($leads->contains(fn ($l) => $l->status === LeadStatus::Bounced) || in_array($email, $blocked ?? self::blockedAddresses($email), true)) {
                $fail("emails to {$email} bounce.");
            } elseif ($leads->contains(fn ($l) => mb_strtolower(trim((string) $l->vessel)) === mb_strtolower(trim((string) $vessel)))) {
                $fail(filled($vessel) ? 'This email is already a lead for this vessel.' : 'This email is already a lead.');
            }
        };
    }

    /** @return list<string> addresses of deleted bounced leads (all of them, or just this one if it is blocked) */
    public static function blockedAddresses(?string $email = null): array
    {
        return DB::table('blocked_addresses')->when($email, fn ($q) => $q->where('email', $email))->pluck('email')->all();
    }

    /** @return list<string> our mailbox addresses, lowercased */
    public static function ownAddresses(): array
    {
        return Mailbox::pluck('address')->map(fn ($a) => mb_strtolower($a))->all();
    }

    /** Saves a validated lead with its three scheduled emails; call inside a transaction. */
    public function save(array $valid, Mailbox $mailbox, ?CarbonInterface $start = null): Lead
    {
        $departmentId = $valid['department_id'] ?? null;
        $phase = (int) ($valid['phase'] ?? 1);
        // Read once per request per set: a paste saves up to 1000 leads.
        $key = $phase.':'.($departmentId ?? 0);
        if (! array_key_exists($key, $this->sets)) { // not ??=: null (General) is a cached answer
            $this->sets[$key] = SequenceStep::setFor($departmentId, $phase);
        }
        $set = $this->sets[$key];
        $steps = $this->steps[$phase.':'.($set ?? 0)] ??= SequenceStep::forSet($set, $phase)->orderBy('position')->get();

        $source = $valid['source'] ?? 'manual';
        // Added by hand: it takes over from a searched lead, so one address never gets two sequences.
        // The searched addresses are read once per request (a paste saves up to 1000 leads).
        $searched = fn () => Lead::where('source', 'search')->where('status', LeadStatus::Active->value);
        if ($source !== 'search' && isset(($this->searched ??= $searched()->pluck('email')->flip()->all())[$valid['email']])) {
            $searched()->where('email', $valid['email'])->get()->each->halt(LeadStatus::Stopped);
        }

        $lead = Lead::create([
            'source' => $source,
            'phase' => $phase,
            'vessel_call_id' => $valid['vessel_call_id'] ?? null,
            'email' => $valid['email'],
            'phone' => $valid['phone'] ?? null,
            'department_label' => $valid['department_label'] ?? null,
            'name' => $valid['name'] ?? null,
            'company' => $valid['company'] ?? null,
            'company_imo' => $valid['company_imo'] ?? null,
            'address' => $valid['address'] ?? null,
            'website' => $valid['website'] ?? null,
            'country' => $valid['country'] ?? null,
            'dept_wise' => (bool) ($valid['dept_wise'] ?? false),
            'vessel' => $valid['vessel'] ?? null,
            'department_id' => $departmentId,
            'sequence_department_id' => $set,
            'send_choice' => $valid['send_choice'],
            'mailbox_id' => $mailbox->id,
            'status' => LeadStatus::Active,
            'unsubscribe_token' => Str::random(64),
        ]);

        foreach ($steps as $step) {
            $lead->messages()->create([
                'mailbox_id' => $mailbox->id,
                'direction' => 'out',
                'step' => $step->position,
                'status' => MessageStatus::Scheduled,
                'due_at' => ($start ?? now())->copy()->addDays($step->day_offset),
            ]);
        }

        return $lead;
    }
}
