<?php

namespace App\Replies;

use App\Enums\MessageStatus;
use App\Models\Lead;
use App\Models\Message;
use App\Transport\MailNotSent;
use App\Transport\MailOutcomeUnknown;
use App\Transport\OutgoingMail;
use App\Transport\Transports;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * An answer typed on the Replies page. It goes to whoever wrote the newest
 * real reply, from the mailbox that received it, in the same thread. It has
 * no unsubscribe line and does not count against the daily limit.
 *
 * The row is saved as `sending` before the send, so a lost connection leaves
 * an `unknown` row instead of nothing; a refused send removes it again.
 */
class ManualReply
{
    private const DUPLICATE_SECONDS = 60;

    /**
     * @throws ValidationException when there is nothing to answer or the same text was just sent
     * @throws MailNotSent|MailOutcomeUnknown
     */
    public function send(Lead $lead, string $body): Message
    {
        $inbound = $lead->messages()->where('direction', 'in')->where('is_auto', false)->latest('received_at')->latest('id')->first();
        if ($inbound === null) {
            throw ValidationException::withMessages(['body' => 'There is no reply to answer yet.']);
        }
        $mailbox = $inbound->mailbox;
        if (! $mailbox->isConnected()) {
            throw ValidationException::withMessages(['body' => "The {$mailbox->label()} mailbox is not connected."]);
        }
        $duplicate = $lead->messages()->where('direction', 'out')->whereNull('step')->where('body', $body)
            ->whereIn('status', [MessageStatus::Sending->value, MessageStatus::Sent->value, MessageStatus::Unknown->value])
            ->where('created_at', '>=', now()->subSeconds(self::DUPLICATE_SECONDS))->exists();
        if ($duplicate) {
            throw ValidationException::withMessages(['body' => 'This answer was just sent.']);
        }

        $earlierIds = $lead->messages()->whereNotNull('message_id')
            ->where(fn ($q) => $q->where('direction', 'in')->orWhere('status', MessageStatus::Sent->value))
            ->orderByRaw('COALESCE(sent_at, received_at, created_at)')->orderBy('id')
            ->pluck('message_id')->unique()->values()->all();
        $subject = (string) ($inbound->subject ?: $lead->messages()->where('step', 1)->value('subject'));
        $threadId = $inbound->thread_id ?? $lead->messages()->where('step', 1)->value('thread_id');

        $mail = new OutgoingMail(
            to: $inbound->from_address,
            subject: preg_match('/^\s*re\s*:/i', $subject) ? $subject : 'Re: '.$subject,
            body: $body,
            messageId: '<'.Str::uuid()->toString().'@seaserviceint.com>',
            inReplyTo: $inbound->message_id,
            references: $earlierIds,
            threadId: $threadId,
        );

        $row = $lead->messages()->create([
            'mailbox_id' => $mailbox->id,
            'direction' => 'out',
            'status' => MessageStatus::Sending,
            'claimed_at' => now(),
            'attempts' => 1,
            'from_address' => $mailbox->address,
            'subject' => $mail->subject,
            'body' => $body,
            'message_id' => $mail->messageId,
            'in_reply_to' => $mail->inReplyTo,
            'thread_id' => $threadId,
        ]);

        try {
            $sent = Transports::for($mailbox)->send($mailbox, $mail);
        } catch (MailNotSent $e) {
            $row->delete();
            throw $e;
        } catch (Throwable $e) {
            $row->update(['status' => MessageStatus::Unknown, 'error' => Str::limit($e->getMessage(), 400)]);
            throw $e instanceof MailOutcomeUnknown ? $e : new MailOutcomeUnknown(Str::limit($e->getMessage(), 400));
        }

        $row->update([
            'status' => MessageStatus::Sent,
            'sent_at' => now(),
            'message_id' => $sent->messageId,
            'remote_id' => $sent->remoteId,
            'thread_id' => $sent->threadId ?? $threadId,
        ]);

        return $row;
    }
}
