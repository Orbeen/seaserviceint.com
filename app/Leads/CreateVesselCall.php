<?php

namespace App\Leads;

use App\Enums\LeadStatus;
use App\Models\Department;
use App\Models\Lead;
use App\Models\Mailbox;
use App\Models\SequenceStep;
use App\Models\VesselCall;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Saves one arrival of a vessel with its contacts. Each contact with an email becomes a lead
 * with its own three scheduled emails: the General ones, or its department's own. The same
 * vessel + ETA again adds the new contacts to the arrival that is already there.
 *
 * Left out without an error: a contact already in this arrival (same address, same department)
 * and an address that unsubscribed before. A contact with only a phone number is kept, with no emails.
 */
class CreateVesselCall
{
    /** Contacts already in an arrival whose details this upload changed. */
    public int $updated = 0;

    public function __construct(private CreateLead $create, private MailboxPicker $picker) {}

    /**
     * @param  array{vessel?: mixed, eta?: mixed, company?: mixed, country?: mixed, listed_on?: mixed, note?: mixed, contacts?: mixed}  $data
     *                                                                                                                                         each contact: email, phone, name, department_id, department_label, and optionally company, company_imo, address, website
     *
     * @throws ValidationException
     */
    public function handle(array $data): VesselCall
    {
        foreach ($data['contacts'] ?? [] as $i => $contact) {
            $data['contacts'][$i]['email'] = mb_strtolower(trim((string) ($contact['email'] ?? ''))) ?: null;
        }
        $oneLine = 'not_regex:/[\r\n]/';
        $v = Validator::make($data, [
            'vessel' => ['required', 'string', 'max:150', $oneLine],
            'eta' => ['required', 'date', 'after_or_equal:today'],
            'company' => ['nullable', 'string', 'max:150', $oneLine],
            'country' => ['nullable', 'string', 'max:100'],
            'listed_on' => ['nullable', 'string', 'max:50'],
            'note' => ['nullable', 'string', 'max:2000'],
            'contacts' => ['required', 'array', 'min:1', 'max:200'],
            'contacts.*.email' => ['nullable', 'required_without:contacts.*.phone', 'email:rfc,filter', 'max:255', Rule::notIn(CreateLead::ownAddresses())],
            'contacts.*.phone' => ['nullable', 'string', 'max:1000'],
            'contacts.*.name' => ['nullable', 'string', 'max:100', $oneLine],
            'contacts.*.department_id' => ['nullable', 'integer', Rule::exists('departments', 'id')],
            'contacts.*.department_label' => ['nullable', 'string', 'max:150'],
            'contacts.*.company' => ['nullable', 'string', 'max:150', $oneLine],
            'contacts.*.company_imo' => ['nullable', 'string', 'regex:/^\d{1,20}$/'],
            'contacts.*.address' => ['nullable', 'string', 'max:500'],
            'contacts.*.website' => ['nullable', 'url:http,https', 'max:255'],
            'contacts.*.country' => ['nullable', 'string', 'max:100', $oneLine],
            'contacts.*.dept_wise' => ['nullable', 'boolean'],
        ], [
            'eta.after_or_equal' => 'The ETA has already passed, so no emails would go.',
            'contacts.*.email.required_without' => 'A contact needs an email or a phone number.',
            'contacts.*.email.not_in' => 'This is one of our own mailboxes.',
        ])->validate();

        if (! SequenceStep::allReady()) {
            throw ValidationException::withMessages(['vessel' => CreateLead::TEMPLATES_MISSING]);
        }

        return DB::transaction(function () use ($v) {
            // One arrival per vessel and day: the Dept Wise sheet has only the date, Main Contacts the hour too.
            $eta = Carbon::parse($v['eta']);
            $call = VesselCall::where('vessel_key', VesselCall::key($v['vessel']))->whereDate('eta', $eta->toDateString())->orderBy('eta')->first();
            if ($call !== null && $call->eta->format('H:i') === '00:00' && $eta->format('H:i') !== '00:00') {
                $call->update(['eta' => $eta]);
            }
            $call ??= VesselCall::create(['vessel_key' => VesselCall::key($v['vessel']), 'eta' => $eta->toDateTimeString(),
                'vessel' => trim(preg_replace('/\s+/', ' ', $v['vessel'])), 'company' => $v['company'] ?? null, 'country' => $v['country'] ?? null,
                'listed_on' => $v['listed_on'] ?? null, 'note' => $v['note'] ?? null]);
            foreach ($v['contacts'] as $contact) {
                $this->add($call, $contact);
            }

            return $call;
        });
    }

    private function add(VesselCall $call, array $contact): void
    {
        $email = $contact['email'] ?? null;
        $departmentId = isset($contact['department_id']) ? (int) $contact['department_id'] : null;

        $same = $call->leads()
            ->when($departmentId === null, fn ($q) => $q->whereNull('department_id'), fn ($q) => $q->where('department_id', $departmentId))
            ->when($email, fn ($q) => $q->where('email', $email), fn ($q) => $q->whereNull('email')->where('phone', $contact['phone']));
        // Already there: the sheet's details win (a new upload of Main Contacts corrects each role's company).
        if ($lead = $same->first()) {
            $lead->fill(array_filter(Arr::only($contact, ['company', 'company_imo', 'address', 'website', 'country', 'name', 'phone']), 'filled'));
            if ($lead->isDirty()) {
                $lead->save();
                $this->updated++;
            }

            return;
        }
        if (($email && Lead::where('email', $email)->whereIn('status', [LeadStatus::Unsubscribed->value, LeadStatus::Bounced->value])->exists()) || ($email && CreateLead::blockedAddresses($email) !== [])) { // or a deleted bounced lead
            return;
        }

        $fields = [
            'vessel_call_id' => $call->id, 'email' => $email, 'phone' => $contact['phone'] ?? null,
            'name' => $contact['name'] ?? null, 'company' => $contact['company'] ?? $call->company, 'vessel' => $call->vessel,
            'company_imo' => $contact['company_imo'] ?? null, 'address' => $contact['address'] ?? null, 'website' => $contact['website'] ?? null,
            'country' => $contact['country'] ?? null, 'dept_wise' => (bool) ($contact['dept_wise'] ?? false),
            'department_id' => $departmentId, 'department_label' => $contact['department_label'] ?? null, 'send_choice' => 'both',
        ];
        if ($email === null) {
            Lead::create($fields + ['mailbox_id' => Mailbox::orderBy('key')->value('id'), 'status' => LeadStatus::NoEmail, 'unsubscribe_token' => Str::random(64)]);

            return;
        }

        // A department's own mailbox when it has a connected one, else the usual turn-taking.
        $own = $departmentId ? Department::find($departmentId)?->mailbox : null;
        $this->create->save($fields, $own?->isConnected() ? $own : $this->picker->pick('both'));
    }
}
