<?php

namespace App\Sequence;

use App\Enums\LeadStatus;
use App\Enums\MessageStatus;
use App\Leads\AddressCheck;
use App\Models\Lead;
use App\Models\Mailbox;
use App\Models\Message;
use App\Models\SequenceStep;
use App\Replies\Sync;
use App\Transport\MailNotSent;
use App\Transport\MailRejected;
use App\Transport\OutgoingMail;
use App\Transport\SentMail;
use App\Transport\Transports;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

/**
 * Sends due sequence emails (cron: every minute), one every `spacing_seconds` per mailbox,
 * so a run sends one or two and the day's emails are spread evenly.
 *
 * A vessel's addresses get emails through its ETA day and nothing after it: one every
 * ETA_GAP_DAYS days, with no limit on how many (after email 3, emails 2 and 3 take turns).
 * One address gets at most one sequence email a day, whatever its leads.
 *
 * Never twice: a row is claimed with one conditional update (scheduled → sending)
 * before anything goes out. When the result is unclear (connection lost, a crash,
 * a row left in `sending`), the row becomes `unknown` and waits for a person.
 *
 * A follow-up goes only after its previous step was sent and after a fresh check
 * for replies; if that check fails, only first emails go this run. The next
 * step's time is set when a step goes out, so a late email moves the rest.
 */
class Sender
{
    private const STALE_MINUTES = 10;

    private const RUN_SECONDS = 50;

    private const COUNTED = ['sending', 'sent', 'unknown'];

    public const ETA_GAP_DAYS = 2;

    public function __construct(private Renderer $renderer, private Sync $sync) {}

    /** @return int emails sent */
    public function run(): int
    {
        $this->expireEta();
        $sent = 0;
        foreach (Mailbox::orderBy('key')->get() as $mailbox) {
            if (! $mailbox->isConnected()) {
                continue;
            }
            try {
                $this->markStale($mailbox);
                // shortcut: each mailbox may use ~50 s of the run, fine for one mailbox; give each its own cron entry if several send at volume
                $deadline = now()->addSeconds(self::RUN_SECONDS);
                while (($wait = $this->waitSeconds($mailbox)) !== null && now()->addSeconds($wait)->lte($deadline)) {
                    if ($wait > 0) {
                        Sleep::for($wait)->seconds();
                    }
                    if (! $this->sendNext($mailbox)) {
                        break;
                    }
                    $sent++;
                }
            } catch (Throwable $e) {
                report($e); // one mailbox's problem must not stop the other
            }
        }

        return $sent;
    }

    /** The oldest due sequence email of this mailbox whose lead is active and whose previous step was sent. */
    public function nextDue(Mailbox $mailbox, bool $firstOnly = false): ?Message
    {
        return Message::query()
            ->where('mailbox_id', $mailbox->id)
            ->where('direction', 'out')
            ->whereNotNull('step')
            ->where('status', MessageStatus::Scheduled->value)
            ->where('due_at', '<=', now())
            ->whereHas('lead', fn ($q) => $q->where('status', LeadStatus::Active->value))
            // With address stopping on, a new lead waits for its check, at most 30 minutes, so a broken check never holds mail.
            ->when(AddressCheck::stops(), fn ($q) => $q->whereHas('lead', fn ($l) => $l->where(fn ($w) => $w->whereNotNull('email_checked_at')
                ->orWhere('created_at', '<', now()->subMinutes(30)))))
            ->when($firstOnly, fn ($q) => $q->where('step', 1))
            // One a day per address: the same address can be a lead of several vessels and departments.
            ->whereNotExists(fn ($e) => $e->selectRaw('1')->from('messages as t')
                ->join('leads as s', 's.id', '=', 't.lead_id')
                ->join('leads as me', 'me.email', '=', 's.email')
                ->whereColumn('me.id', 'messages.lead_id')
                ->whereNotNull('t.step')
                ->whereIn('t.status', self::COUNTED)
                ->where('t.claimed_at', '>=', today()))
            ->unless($this->hasRoomForLater($mailbox), fn ($q) => $q->whereHas('lead', fn ($l) => $l->where('source', '!=', 'search')->where('phase', 1)))
            ->where(fn ($q) => $q->where('step', 1)->orWhereExists(fn ($e) => $e->selectRaw('1')
                ->from('messages as prev')
                ->whereColumn('prev.lead_id', 'messages.lead_id')
                ->whereRaw('prev.step = messages.step - 1')
                ->where('prev.status', MessageStatus::Sent->value)))
            // Phase 1 leads added by hand go first: a vessel arrives on a set day. Phase 2 and searched leads get what is left.
            ->orderByRaw("(select case when leads.source = 'search' or leads.phase = 2 then 1 else 0 end from leads where leads.id = messages.lead_id)")
            ->orderBy('due_at')
            ->orderBy('id')
            ->first();
    }

    /** Phase 2 and searched leads only get what today's limit has left after the Phase 1 hand-added emails still due later today. */
    private function hasRoomForLater(Mailbox $mailbox): bool
    {
        $used = Message::where('mailbox_id', $mailbox->id)->whereNotNull('step')
            ->whereIn('status', self::COUNTED)->where('claimed_at', '>=', today())->count();
        $waiting = Message::where('mailbox_id', $mailbox->id)->whereNotNull('step')
            ->where('status', MessageStatus::Scheduled->value)
            ->whereBetween('due_at', [now()->addSecond(), today()->endOfDay()])
            ->whereHas('lead', fn ($q) => $q->where('status', LeadStatus::Active->value)->where('source', '!=', 'search')->where('phase', 1))
            ->count();

        return $mailbox->daily_limit - $used > $waiting;
    }

    /** Atomically take a scheduled row. False when another run already took it. */
    public function claim(Message $message): bool
    {
        return Message::whereKey($message->id)
            ->where('status', MessageStatus::Scheduled->value)
            ->update([
                'status' => MessageStatus::Sending->value,
                'claimed_at' => now(),
                'attempts' => DB::raw('attempts + 1'),
                'updated_at' => now(),
            ]) === 1;
    }

    /**
     * Put a failed or unclear sequence email back in the queue (the Retry button).
     *
     * @throws InvalidArgumentException with a message for the screen
     */
    public function retry(Message $message): void
    {
        $this->assertProblem($message);
        if ($message->lead->status !== LeadStatus::Active) {
            throw new InvalidArgumentException('This lead is no longer active, so nothing more is sent.');
        }

        $message->update(['status' => MessageStatus::Scheduled, 'due_at' => now(), 'attempts' => 0, 'error' => null]);
    }

    /**
     * The person checked the Sent folder and the email did go out (the Mark as sent button).
     *
     * @throws InvalidArgumentException with a message for the screen
     */
    public function markSent(Message $message): void
    {
        $this->assertProblem($message);

        $message->update(['status' => MessageStatus::Sent, 'sent_at' => $message->claimed_at ?? now(), 'error' => null]);
        $this->afterSent($message);
    }

    private function assertProblem(Message $message): void
    {
        if ($message->step === null || ! in_array($message->status, [MessageStatus::Failed, MessageStatus::Unknown], true)) {
            throw new InvalidArgumentException('Only a failed or unclear sequence email can be changed.');
        }
    }

    /**
     * After a step is sent: time the next step, or finish the lead after the last one.
     * A vessel's lead gets the next one ETA_GAP_DAYS days later, as long as that is not after the ETA day.
     */
    public function afterSent(Message $message): void
    {
        $lead = Lead::find($message->lead_id);
        $next = Message::where('lead_id', $lead->id)->where('step', $message->step + 1)->first();
        $due = $message->sent_at->copy()->addDays(self::ETA_GAP_DAYS);
        if ($next === null) {
            if ($lead->vesselCall === null || $lead->status !== LeadStatus::Active || ! $this->followUp($message, $due)) {
                Lead::whereKey($lead->id)->where('status', LeadStatus::Active->value)
                    ->update(['status' => LeadStatus::Finished->value, 'updated_at' => now()]);
            }

            return;
        }
        if ($next->status !== MessageStatus::Scheduled) {
            return;
        }
        if ($lead->vesselCall !== null) {
            $next->update(['due_at' => $due]);

            return;
        }

        $offsets = SequenceStep::forSet($lead->sequence_department_id, $lead->phase)->pluck('day_offset', 'position');
        $firstSentAt = Message::where('lead_id', $message->lead_id)->where('step', 1)->value('sent_at');
        $fromFirst = Carbon::parse($firstSentAt ?? $message->sent_at)->addDays($offsets[$next->step]);
        $fromThis = $message->sent_at->copy()->addDays($offsets[$next->step] - $offsets[$message->step]);

        $next->update(['due_at' => $fromFirst->max($fromThis)]);
    }

    /** A finished vessel lead goes on after its ETA moved later. False when the ETA leaves no day for another email. */
    public function resume(Lead $lead): bool
    {
        $last = $lead->messages()->whereNotNull('step')->where('status', MessageStatus::Sent->value)->orderByDesc('step')->first();
        if ($last === null || ! $this->followUp($last, $last->sent_at->copy()->addDays(self::ETA_GAP_DAYS)->max(now()))) {
            return false;
        }
        $lead->update(['status' => LeadStatus::Active]);

        return true;
    }

    /** Schedules the email after $last, when $due is not after the vessel's ETA day. */
    private function followUp(Message $last, Carbon $due): bool
    {
        if ($due->toDateString() > $last->lead->vesselCall->eta->toDateString()) {
            return false;
        }
        Message::firstOrCreate(['lead_id' => $last->lead_id, 'step' => $last->step + 1], [
            'mailbox_id' => $last->mailbox_id,
            'direction' => 'out',
            'status' => MessageStatus::Scheduled,
            'due_at' => $due,
        ]);

        return true;
    }

    private function sendNext(Mailbox $mailbox): bool
    {
        $message = $this->nextDue($mailbox);
        if ($message === null) {
            return false;
        }

        if ($message->step > 1) {
            try {
                $this->sync->run($mailbox);
                $message = $this->nextDue($mailbox);
            } catch (Throwable $e) {
                $mailbox->update(['last_error' => 'Could not check for replies: '.Str::limit($e->getMessage(), 400)]);
                $message = $this->nextDue($mailbox, firstOnly: true);
            }
            if ($message === null) {
                return false;
            }
        }

        if (! $this->claim($message)) {
            return false;
        }
        // Nothing has gone out yet: an error here is "failed", never "may have been sent".
        try {
            $message->refresh();
            $lead = $message->lead()->first();
            if ($lead->vesselCall?->etaPassed()) { // checked again right before sending: the ETA may have been changed
                $lead->halt(LeadStatus::EtaPassed);
            }
            if ($lead->status !== LeadStatus::Active) {
                $message->update(['status' => MessageStatus::Cancelled]);

                return false;
            }
            $mail = $this->compose($message, $lead, $mailbox);
        } catch (Throwable $e) {
            report($e);
            $message->update(['status' => MessageStatus::Failed, 'error' => 'Could not prepare the email: '.Str::limit($e->getMessage(), 400)]);

            return false;
        }

        try {
            $result = Transports::for($mailbox)->send($mailbox, $mail);
        } catch (MailRejected $e) {
            $message->update(['status' => MessageStatus::Failed, 'error' => 'The address was refused: '.Str::limit($e->getMessage(), 400)]);
            $lead->halt(LeadStatus::Bounced);

            return false;
        } catch (MailNotSent $e) {
            $this->refused($message, $mailbox, $e);

            return false;
        } catch (Throwable $e) {
            report($e);
            $message->update([
                'status' => MessageStatus::Unknown,
                'error' => 'It may or may not have been sent: '.Str::limit($e->getMessage(), 400),
            ]);

            return false;
        }

        $this->recordSent($message, $result);

        return true;
    }

    private function compose(Message $message, Lead $lead, Mailbox $mailbox): OutgoingMail
    {
        $earlier = Message::where('lead_id', $lead->id)
            ->whereNotNull('step')
            ->where('step', '<', $message->step)
            ->where('status', MessageStatus::Sent->value)
            ->orderBy('step')
            ->get();
        $first = $earlier->first();
        $content = $this->content($message, $lead, $first?->subject);

        $mail = new OutgoingMail(
            to: $lead->email,
            subject: $content['subject'],
            body: $content['body'],
            messageId: '<'.Str::uuid()->toString().'@seaserviceint.com>',
            inReplyTo: $earlier->last()?->message_id,
            references: $earlier->pluck('message_id')->filter()->values()->all(),
            threadId: $first?->thread_id,
            unsubscribeUrl: route('unsubscribe', $lead->unsubscribe_token),
        );

        $message->update([
            'subject' => $mail->subject,
            'body' => $mail->body,
            'message_id' => $mail->messageId,
            'in_reply_to' => $mail->inReplyTo,
            'thread_id' => $mail->threadId,
            'from_address' => $mailbox->address,
        ]);

        return $mail;
    }

    /**
     * Subject and text of a sequence email: the lead's set, or the text typed for this lead only.
     *
     * @return array{subject: string, body: string}
     */
    private function content(Message $message, Lead $lead, ?string $firstSubject): array
    {
        $set = SequenceStep::forSet($lead->sequence_department_id, $lead->phase)->get()->keyBy('position');
        $step = $set->get(SequenceStep::positionFor($message->step, $set->count()))
            ?? throw new InvalidArgumentException("Email {$message->step} of this lead's email set is missing. Check Settings, then press Retry.");
        $ownBody = filled($message->override_body);
        $ownSubject = $message->step === 1 && filled($message->override_subject);
        if ((! $ownBody && blank($step->body)) || ($message->step === 1 && ! $ownSubject && blank($step->subject))) {
            throw new InvalidArgumentException("Email {$message->step} of this lead's email set is empty. Write it in Settings, then press Retry.");
        }
        $content = $this->renderer->render($step, $lead, $firstSubject);

        $out = [
            'subject' => $ownSubject ? $message->override_subject : $content['subject'],
            'body' => $ownBody ? rtrim($message->override_body).Renderer::FOOTER : $content['body'],
        ];
        if ($left = Renderer::unknown($out['subject'].' '.$out['body'])) {
            throw new InvalidArgumentException("Email {$message->step} still has ".implode(', ', $left).' in it, which would go out as typed. Correct the text in Settings, then press Retry.');
        }

        return $out;
    }

    /**
     * What a sequence email says and where it goes, as it was sent or as it would go now.
     *
     * @return array{from: string, to: string, subject: string, body: string}
     */
    public function preview(Message $message): array
    {
        $lead = $message->lead;
        if (in_array($message->status, [MessageStatus::Sent, MessageStatus::Unknown, MessageStatus::Sending], true) && filled($message->body)) {
            return ['from' => (string) $message->from_address, 'to' => $lead->email, 'subject' => (string) $message->subject, 'body' => (string) $message->body];
        }
        $firstSubject = null;
        if ($message->step > 1) {
            $first = $lead->messages()->where('step', 1)->first();
            $firstSubject = $first ? $this->preview($first)['subject'] : null;
        }
        try {
            $content = $this->content($message, $lead, $firstSubject);
        } catch (InvalidArgumentException $e) {
            $content = ['subject' => '', 'body' => $e->getMessage()];
        }

        return ['from' => $message->mailbox->address, 'to' => $lead->email] + $content;
    }

    private function recordSent(Message $message, SentMail $result): void
    {
        $message->update([
            'status' => MessageStatus::Sent,
            'sent_at' => now(),
            'message_id' => $result->messageId,
            'remote_id' => $result->remoteId,
            'thread_id' => $result->threadId ?? $message->thread_id,
            'error' => null,
        ]);
        $this->afterSent($message);
    }

    private function refused(Message $message, Mailbox $mailbox, MailNotSent $e): void
    {
        $pause = (int) config('mailboxes.pause_minutes');
        $error = 'Refused by the mail server: '.Str::limit($e->getMessage(), 400);
        $giveUp = $message->attempts >= (int) config('mailboxes.max_attempts');

        $message->update($giveUp
            ? ['status' => MessageStatus::Failed, 'error' => $error]
            : ['status' => MessageStatus::Scheduled, 'due_at' => now()->addMinutes($pause), 'error' => $error]);
        $mailbox->update(['paused_until' => now()->addMinutes($pause), 'last_error' => $error]);
    }

    private function markStale(Mailbox $mailbox): void
    {
        Message::where('mailbox_id', $mailbox->id)
            ->where('status', MessageStatus::Sending->value)
            ->where('claimed_at', '<', now()->subMinutes(self::STALE_MINUTES))
            ->update([
                'status' => MessageStatus::Unknown->value,
                'error' => 'No answer from the mail server within 10 minutes. It may have been sent.',
                'updated_at' => now(),
            ]);
    }

    /** Leads whose vessel's ETA day is over (Bangladesh time) get nothing more. */
    private function expireEta(): void
    {
        Lead::where('status', LeadStatus::Active->value)
            ->whereHas('vesselCall', fn ($q) => $q->where('eta', '<', today()))
            ->get()->each->halt(LeadStatus::EtaPassed);
    }

    /**
     * Seconds until this mailbox may send its next sequence email; null when it may not today
     * (paused, or the daily limit since midnight Bangladesh time is reached).
     */
    private function waitSeconds(Mailbox $mailbox): ?int
    {
        if ($mailbox->paused_until?->isFuture()) {
            return null;
        }
        $rows = fn () => Message::where('mailbox_id', $mailbox->id)->whereNotNull('step');
        if ($rows()->whereIn('status', self::COUNTED)->where('claimed_at', '>=', today())->count() >= $mailbox->daily_limit) {
            return null;
        }
        $last = $rows()->max('claimed_at');
        $free = $last === null ? now() : Carbon::parse($last)->addSeconds((int) config('mailboxes.spacing_seconds'));

        return max(0, (int) ceil(now()->diffInSeconds($free, false)));
    }
}
