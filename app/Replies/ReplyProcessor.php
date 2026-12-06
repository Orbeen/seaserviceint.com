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
 * A real reply stops the sequence; one that clearly asks not to be emailed
 * (optOut() 'stop') unsubscribes the address for good. An automatic reply
 * (out of office, delay notice) is kept for reading but changes nothing. A permanent bounce stops
 * the sequence as bounced. Unsubscribed and bounced leads keep their status.
 */
class ReplyProcessor
{
    private const MAX_BODY = 200_000;

    // Clear requests not to be emailed: the address is unsubscribed at once.
    private const STRONG = '/\b(unsubscribe|opt (me |us )?out\b|remove (me|us)\b|remove (my|our) (e-?mail|address|contact|name)|from (your|the) (mailing |e-?mail |contact |distribution )?list\b'
        .'|take (me|us|(my|our) (e-?mail|address|name)) off\b|stop (e-?mailing|mailing|sending|contacting|writing)\b|please stop\b'
        .'|(do not|don\'?t|dont) (e-?mail|contact|mail|write to|send) (me|us|this address)\b|leave (me|us) alone\b)/iu';

    // A polite no: only flagged on the conversation page, a person decides. "wrong person" is left out: in shipping it usually redirects to another address.
    private const SOFT = '/\b(not interested|no longer interested|no,? thanks?\b|no thank you|(we are|we\'re|i am|i\'m) all set\b|went with (another|a different|someone else)'
        .'|not (a fit|for us)\b|pass on this\b|no requirement\b|already (have|use|work with) (an?|our) (own |local |regular |appointed )?(agent|supplier|chandler|vendor|provider|partner)s?\b)/iu';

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
            ->latest('id') // an address can be a lead for several vessels: the newest one we emailed
            ->first();
    }

    private function applyRules(Lead $lead, IncomingMail $mail): void
    {
        if (in_array($lead->status, [LeadStatus::Unsubscribed, LeadStatus::Bounced], true)) {
            return;
        }
        if ($mail->isBounce) {
            $lead->bounced();

            return;
        }
        if (! $mail->isAutoReply) {
            self::optOut($mail->body) === 'stop' ? $lead->unsubscribe() : $lead->replied();
        }
    }

    /** 'stop' (asks not to be emailed), 'soft' (sounds like a no) or null, from the reply's own text only. */
    public static function optOut(string $body): ?string
    {
        $fresh = self::freshText($body);
        if (self::asksToStop($fresh) || preg_match(self::STRONG, $fresh)) {
            return 'stop';
        }

        return preg_match(self::SOFT, $fresh) ? 'soft' : null;
    }

    /** The text above the quoted history: every reply quotes our own footer, which says "reply STOP". */
    public static function freshText(string $body): string
    {
        $fresh = [];
        foreach (preg_split('/\R/u', $body) ?: [] as $line) {
            $t = trim($line);
            if (str_starts_with($t, '>') || $t === '--' || preg_match('/\bwrote:$|^-{3,}|^_{5,}|^(from|sent|von|de):\s/iu', $t)
                || str_contains(mb_strtolower($t), 'prefer not to receive further emails')) {
                break;
            }
            $fresh[] = $line;
        }

        return implode("\n", $fresh);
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
