<?php

namespace App\Replies;

use App\Enums\LeadStatus;
use App\Enums\MessageStatus;
use App\Models\Lead;
use App\Models\Mailbox;
use App\Models\Message;
use App\Transport\IncomingMail;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;

/**
 * Files one incoming mail under its lead and applies the stop rules.
 *
 * Matching, first hit wins: a Message-ID we sent in In-Reply-To/References
 * (so a colleague answering in the thread counts), then the mailbox's thread
 * id, then the bounced address, then the sender's address. The address
 * matches need an email we already sent to that lead (for a bounce: from
 * this mailbox). Anything else is not ours and is not stored.
 *
 * A real reply stops the sequence. An automatic reply (out of office, delay
 * notice) is kept for reading but changes nothing. A permanent bounce stops
 * the sequence as bounced. Unsubscribed and bounced leads keep their status.
 */
class ReplyProcessor
{
    private const MAX_BODY = 200_000;

    public function process(Mailbox $mailbox, IncomingMail $mail): ?Message
    {
        $from = self::address($mail->from);
        $ownAddresses = Mailbox::pluck('address')->map(fn ($a) => mb_strtolower($a))->all();

        if (in_array($from, $ownAddresses, true)
            || ($mail->messageId && Message::where('direction', 'out')->where('message_id', self::id($mail->messageId))->exists())
            || Message::where('mailbox_id', $mailbox->id)->where('remote_id', $mail->remoteId)->exists()) {
            return null;
        }

        $lead = $this->match($mailbox, $mail, $from);
        if ($lead === null) {
            return null;
        }

        try {
            $stored = $lead->messages()->create([
                'mailbox_id' => $mailbox->id,
                'direction' => 'in',
                'status' => MessageStatus::Received,
                'received_at' => $mail->receivedAt,
                'is_auto' => $mail->isAutoReply || $mail->isBounce,
                // varchar(255) columns: one over-long header must not block every later sync on MySQL.
                'from_address' => mb_substr($from, 0, 255),
                'subject' => Str::limit($mail->subject, 250),
                'body' => mb_substr($mail->body, 0, self::MAX_BODY),
                'message_id' => $mail->messageId ? mb_substr(self::id($mail->messageId), 0, 255) : null,
                'in_reply_to' => $mail->referencedIds ? mb_substr(self::id($mail->referencedIds[array_key_last($mail->referencedIds)]), 0, 255) : null,
                'thread_id' => $mail->threadId ? mb_substr($mail->threadId, 0, 255) : null,
                'remote_id' => mb_substr($mail->remoteId, 0, 255),
            ]);
        } catch (UniqueConstraintViolationException) {
            return null;
        }

        $this->applyRules($lead, $mail);

        return $stored;
    }

    private function match(Mailbox $mailbox, IncomingMail $mail, string $from): ?Lead
    {
        $ids = array_map(self::id(...), $mail->referencedIds);
        if ($ids !== []) {
            $leadId = Message::where('direction', 'out')->whereIn('message_id', $ids)->value('lead_id');
            if ($leadId) {
                return Lead::find($leadId);
            }
        }

        if ($mail->threadId) {
            $leadId = Message::where('mailbox_id', $mailbox->id)->where('direction', 'out')
                ->where('thread_id', $mail->threadId)->value('lead_id');
            if ($leadId) {
                return Lead::find($leadId);
            }
        }

        if ($mail->isBounce) {
            return $mail->bouncedAddress ? $this->emailedLead(self::address($mail->bouncedAddress), $mailbox) : null;
        }

        // A lead may answer to either mailbox (office@ is on the website), so any mailbox's email counts.
        return $this->emailedLead($from);
    }

    /**
     * Address matches are easy to fake, so they only count for a lead we have
     * already emailed; a bounce must come back to the mailbox that sent it.
     */
    private function emailedLead(string $address, ?Mailbox $sentFrom = null): ?Lead
    {
        return Lead::where('email', $address)
            ->whereHas('messages', fn ($q) => $q->where('direction', 'out')->where('status', MessageStatus::Sent->value)
                ->when($sentFrom, fn ($q) => $q->where('mailbox_id', $sentFrom->id)))
            ->latest('id')->first(); // one lead per vessel: the newest one with that address
    }

    private function applyRules(Lead $lead, IncomingMail $mail): void
    {
        if (in_array($lead->status, [LeadStatus::Unsubscribed, LeadStatus::Bounced], true)) {
            return;
        }
        if ($mail->isBounce) {
            if ($lead->status !== LeadStatus::Replied) {
                $lead->haltAddress(LeadStatus::Bounced);
            }

            return;
        }
        if (! $mail->isAutoReply) {
            self::asksToStop($mail->body) ? $lead->haltAddress(LeadStatus::Unsubscribed) : $lead->halt(LeadStatus::Replied);
        }
    }

    /** The footer asks people to reply "STOP": a first line that is only a stop word means unsubscribe. */
    public static function asksToStop(string $body): bool
    {
        $first = strtok(ltrim($body), "\n") ?: '';
        $words = trim(mb_strtolower(preg_replace('/[^\pL\s]+/u', ' ', $first)));

        return in_array(preg_replace('/\s+/', ' ', $words), ['stop', 'unsubscribe', 'remove', 'remove me', 'please remove me', 'please stop', 'stop please', 'unsubscribe me', 'please unsubscribe me'], true);
    }

    /** "Rahim <Rahim@Example.com>" → "rahim@example.com" */
    public static function address(string $value): string
    {
        if (preg_match('/<([^<>]+)>/', $value, $m)) {
            $value = $m[1];
        }

        return mb_strtolower(trim($value));
    }

    /** Message-IDs are compared with angle brackets. */
    public static function id(string $value): string
    {
        return '<'.trim($value, " \t<>").'>';
    }
}
