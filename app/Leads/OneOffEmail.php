<?php

namespace App\Leads;

use App\Enums\LeadStatus;
use App\Enums\MessageStatus;
use App\Models\Lead;
use App\Models\Mailbox;
use App\Models\Message;
use App\Sequence\Renderer;
use App\Transport\MailNotSent;
use App\Transport\MailOutcomeUnknown;
use App\Transport\OutgoingMail;
use App\Transport\Transports;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * The "New email" page: one email, typed by hand, sent right away from the chosen mailbox.
 * It is stored as a message of a lead (a new lead gets status "manual"), so replies are
 * matched and shown on Replies. It never touches the lead's scheduled sequence emails,
 * carries the unsubscribe line, and is not counted in the daily limit.
 *
 * Like an answer on Replies: saved as `sending` first; a refused send removes the row
 * (and a lead made for it); an unclear outcome is kept as `unknown`.
 */
class OneOffEmail
{
    private const DUPLICATE_SECONDS = 60;

    private static function fullBody(string $body, Lead $lead): string
    {
        return rtrim($body).Renderer::FOOTER;
    }

    /**
     * @param  array{mailbox?: mixed, to?: mixed, company?: mixed, department_id?: mixed, subject?: mixed, body?: mixed}  $data
     *
     * @throws ValidationException|MailNotSent|MailOutcomeUnknown
     */
    public function send(array $data): Message
    {
        $data['to'] = mb_strtolower(trim((string) ($data['to'] ?? '')));
        $data['company'] = trim((string) ($data['company'] ?? '')) ?: null;
        $data['department_id'] = ($data['department_id'] ?? '') === '' ? null : $data['department_id'];
        $own = Mailbox::pluck('address')->map(fn ($a) => mb_strtolower($a))->all();

        $v = Validator::make($data, [
            'mailbox' => ['required', 'string', Rule::in(Mailbox::pluck('key')->all())],
            'to' => ['required', 'email:rfc,filter', 'max:255', Rule::notIn($own)],
            'company' => ['nullable', 'string', 'max:150', 'not_regex:/[\r\n]/'],
            'department_id' => ['nullable', 'integer', Rule::exists('departments', 'id')],
            'subject' => ['required', 'string', 'max:200', 'not_regex:/[\r\n]/'],
            'body' => ['required', 'string', 'max:20000'],
        ], [
            'to.not_in' => 'This is one of our own mailboxes.',
            'subject.not_regex' => 'The subject must be on one line.',
        ])->validate();

        $mailbox = Mailbox::where('key', $v['mailbox'])->sole();
        if (! $mailbox->isConnected()) {
            throw ValidationException::withMessages(['mailbox' => "The {$mailbox->label()} mailbox is not connected."]);
        }

        $sameAddress = Lead::where('email', $v['to'])->latest('id')->get();
        $blocked = $sameAddress->first(fn ($l) => in_array($l->status, [LeadStatus::Unsubscribed, LeadStatus::Bounced], true));
        if ($blocked) {
            throw ValidationException::withMessages(['to' => "{$blocked->email} has {$blocked->status->value}; no more emails go there."]);
        }
        if (DB::table('blocked_addresses')->where('email', $v['to'])->exists()) { // a deleted bounced lead
            throw ValidationException::withMessages(['to' => "{$v['to']} has bounced; no more emails go there."]);
        }
        $lead = $sameAddress->first(); // with several vessels, the newest lead of this address
        if ($lead && $lead->messages()->where('direction', 'out')->whereNull('step')
            ->where('subject', $v['subject'])->where('body', self::fullBody($v['body'], $lead))
            ->where('created_at', '>=', now()->subSeconds(self::DUPLICATE_SECONDS))->exists()) {
            throw ValidationException::withMessages(['body' => 'This email was just sent.']);
        }

        $newLead = $lead === null;
        [$lead, $row, $mail] = DB::transaction(function () use ($lead, $v, $mailbox) {
            if ($lead === null) {
                $lead = Lead::create([
                    'email' => $v['to'], 'company' => $v['company'], 'department_id' => $v['department_id'],
                    'send_choice' => $mailbox->key, 'mailbox_id' => $mailbox->id,
                    'status' => LeadStatus::Manual, 'unsubscribe_token' => Str::random(64),
                ]);
            } else {
                // Only fill what the lead does not have yet.
                $lead->update(array_filter([
                    'company' => $lead->company ?? $v['company'],
                    'department_id' => $lead->department_id ?? $v['department_id'],
                ], fn ($value) => $value !== null));
            }
            $unsubscribe = route('unsubscribe', $lead->unsubscribe_token);
            $mail = new OutgoingMail(
                to: $lead->email,
                subject: $v['subject'],
                body: self::fullBody($v['body'], $lead),
                messageId: '<'.Str::uuid()->toString().'@seaservint.com>',
                unsubscribeUrl: $unsubscribe,
            );
            $row = $lead->messages()->create([
                'mailbox_id' => $mailbox->id, 'direction' => 'out', 'status' => MessageStatus::Sending,
                'claimed_at' => now(), 'attempts' => 1, 'from_address' => $mailbox->address,
                'subject' => $mail->subject, 'body' => $mail->body, 'message_id' => $mail->messageId,
            ]);

            return [$lead, $row, $mail];
        });

        try {
            $sent = Transports::for($mailbox)->send($mailbox, $mail);
        } catch (MailNotSent $e) {
            $row->delete();
            if ($newLead) {
                $lead->delete();
            }
            throw $e;
        } catch (Throwable $e) {
            $row->update(['status' => MessageStatus::Unknown, 'error' => Str::limit($e->getMessage(), 400)]);
            throw $e instanceof MailOutcomeUnknown ? $e : new MailOutcomeUnknown(Str::limit($e->getMessage(), 400));
        }

        $row->update([
            'status' => MessageStatus::Sent, 'sent_at' => now(),
            'message_id' => $sent->messageId, 'remote_id' => $sent->remoteId, 'thread_id' => $sent->threadId,
        ]);

        return $row;
    }
}
