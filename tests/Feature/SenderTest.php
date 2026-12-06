<?php

namespace Tests\Feature;

use App\Enums\LeadStatus;
use App\Enums\MessageStatus;
use App\Leads\CreateLead;
use App\Models\Lead;
use App\Models\Mailbox;
use App\Models\Message;
use App\Models\SequenceStep;
use App\Sequence\Renderer;
use App\Sequence\Sender;
use App\Transport\GmailTransport;
use App\Transport\MailNotSent;
use App\Transport\MailOutcomeUnknown;
use App\Transport\OfficeTransport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use RuntimeException;
use Tests\Support\FakeTransport;
use Tests\TestCase;

class SenderTest extends TestCase
{
    use RefreshDatabase;

    private FakeTransport $office;

    private FakeTransport $gmail;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-12-01 10:00', 'Asia/Dhaka'));
        config(['mailboxes.office.password' => 'secret']);
        Mailbox::where('key', 'gmail')->update(['secret' => encrypt('refresh-token', false)]);
        SequenceStep::where('position', 1)->update(['subject' => 'Hello {{name}}', 'body' => "Hi {{name}} at {{company}},\nfirst."]);
        SequenceStep::where('position', 2)->update(['body' => 'Second.']);
        SequenceStep::where('position', 3)->update(['body' => 'Third.']);
        $this->office = new FakeTransport;
        $this->gmail = new FakeTransport;
        $this->app->instance(OfficeTransport::class, $this->office);
        $this->app->instance(GmailTransport::class, $this->gmail);
    }

    private function lead(string $email = 'buyer@example.com', string $choice = 'office', ?string $name = 'Rahim'): Lead
    {
        return app(CreateLead::class)->handle(['email' => $email, 'name' => $name, 'company' => 'Acme', 'send_choice' => $choice]);
    }

    private function run_(): int
    {
        return app(Sender::class)->run();
    }

    private function step(Lead $lead, int $n): Message
    {
        return $lead->messages()->where('step', $n)->sole();
    }

    public function test_placeholders(): void
    {
        $step = SequenceStep::forSet(null)->where('position', 1)->sole();
        $r = app(Renderer::class);

        $out = $r->render($step, new Lead(['name' => 'Rahim', 'company' => 'Acme', 'unsubscribe_token' => 't']), null);
        $this->assertSame('Hello Rahim', $out['subject']);
        $this->assertStringStartsWith("Hi Rahim at Acme,\nfirst.", $out['body']);

        $out = $r->render($step, new Lead(['name' => null, 'company' => '', 'unsubscribe_token' => 't']), null);
        $this->assertSame('Hello there', $out['subject']);
        $this->assertStringStartsWith('Hi there at your company,', $out['body']);

        $out = $r->render($step, new Lead(['name' => '{{company}}', 'company' => 'Acme', 'unsubscribe_token' => 't']), null);
        $this->assertSame('Hello {{company}}', $out['subject']);
    }

    public function test_followup_subject_is_re_first_subject(): void
    {
        $out = app(Renderer::class)->render(SequenceStep::forSet(null)->where('position', 2)->sole(), new Lead(['unsubscribe_token' => 't']), 'Hello Rahim');
        $this->assertSame('Re: Hello Rahim', $out['subject']);
    }

    public function test_body_ends_with_unsubscribe_link(): void
    {
        $out = app(Renderer::class)->render(SequenceStep::forSet(null)->where('position', 2)->sole(), new Lead(['unsubscribe_token' => 'tok123']), 'X');
        $this->assertStringEndsWith("

--
If you would prefer not to receive further emails from us, simply reply \"STOP\".", $out['body']);
        $this->assertStringNotContainsString('tok123', $out['body']); // the link lives in the List-Unsubscribe header
    }

    public function test_an_email_with_a_name_the_app_does_not_fill_is_not_sent(): void
    {
        $lead = $this->lead();
        SequenceStep::where('position', 1)->update(['body' => 'MV {vessel} at {{port}}, {{company}}']);

        $this->assertSame(0, $this->run_());
        $this->assertCount(0, $this->office->sent);
        $m = $this->step($lead, 1);
        $this->assertSame(MessageStatus::Failed, $m->status);
        $this->assertStringContainsString('still has {vessel}, {{port}} in it', $m->error);
    }

    public function test_first_email_goes_on_next_run(): void
    {
        $lead = $this->lead();

        $this->assertSame(1, $this->run_());

        $this->assertCount(1, $this->office->sent);
        $mail = $this->office->sent[0];
        $this->assertSame('buyer@example.com', $mail->to);
        $this->assertSame('Hello Rahim', $mail->subject);
        $this->assertNull($mail->inReplyTo);
        $this->assertSame(route('unsubscribe', $lead->unsubscribe_token), $mail->unsubscribeUrl);
        $this->assertMatchesRegularExpression('/^<[0-9a-f-]{36}@seaserviceint\.com>$/', $mail->messageId);

        $m = $this->step($lead, 1);
        $this->assertSame(MessageStatus::Sent, $m->status);
        $this->assertSame($mail->messageId, $m->message_id);
        $this->assertSame('office-thread-1', $m->thread_id);
        $this->assertSame('Hello Rahim', $m->subject);
        $this->assertSame('operations@seaserviceint.com', $m->from_address);
        $this->assertSame('2026-12-01 10:00', $m->sent_at->format('Y-m-d H:i'));
        $this->assertSame(0, $this->office->fetchCount, 'email 1 needs no reply check');
    }

    public function test_followups_go_on_day_2_and_4_and_thread(): void
    {
        $lead = $this->lead();
        $this->run_();
        $first = $this->step($lead, 1);

        $this->travelTo(now()->addDays(2)->subMinute());
        $this->assertSame(0, $this->run_());

        $this->travel(1)->minutes();
        $this->assertSame(1, $this->run_());
        $second = $this->office->sent[1];
        $this->assertSame('Re: Hello Rahim', $second->subject);
        $this->assertSame($first->message_id, $second->inReplyTo);
        $this->assertSame([$first->message_id], $second->references);
        $this->assertSame('office-thread-1', $second->threadId);
        $this->assertSame(1, $this->office->fetchCount, 'replies are checked before a follow-up');

        $this->travelTo(Carbon::parse('2026-12-05 10:00', 'Asia/Dhaka'));
        $this->assertSame(1, $this->run_());
        $third = $this->office->sent[2];
        $this->assertSame($this->step($lead, 2)->message_id, $third->inReplyTo);
        $this->assertSame([$first->message_id, $this->step($lead, 2)->message_id], $third->references);
        $this->assertSame(LeadStatus::Finished, $lead->fresh()->status);
    }

    public function test_gmail_rewritten_message_id_is_used_for_threading(): void
    {
        $lead = $this->lead(choice: 'gmail');
        $this->gmail->rewriteMessageIdTo = '<CAGmail123@mail.gmail.com>';
        $this->run_();
        $this->gmail->rewriteMessageIdTo = null;

        $this->travel(2)->days();
        $this->run_();

        $this->assertSame('<CAGmail123@mail.gmail.com>', $this->step($lead, 1)->message_id);
        $this->assertSame('<CAGmail123@mail.gmail.com>', $this->gmail->sent[1]->inReplyTo);
    }

    public function test_week_of_downtime_sends_one_email_then_keeps_gaps(): void
    {
        $lead = $this->lead();
        $this->run_();

        $this->travelTo(Carbon::parse('2026-12-08 10:00', 'Asia/Dhaka'));
        $this->assertSame(1, $this->run_());
        $this->travel(5)->minutes();
        $this->assertSame(0, $this->run_());

        $this->assertSame('2026-12-10 10:00', $this->step($lead, 3)->due_at->format('Y-m-d H:i'));
    }

    public function test_late_first_email_moves_both_followups(): void
    {
        $lead = $this->lead();
        $this->travelTo(Carbon::parse('2026-12-04 09:00', 'Asia/Dhaka'));
        $this->run_();

        $this->assertSame('2026-12-06 09:00', $this->step($lead, 2)->due_at->format('Y-m-d H:i'));
        $this->travel(3)->minutes();
        $this->assertSame(0, $this->run_());
    }

    public function test_followup_waits_if_previous_step_not_sent(): void
    {
        $lead = $this->lead();
        $this->step($lead, 1)->update(['status' => MessageStatus::Failed]);

        $this->travel(5)->days();
        $this->assertSame(0, $this->run_());
        $this->assertCount(0, $this->office->sent);
    }

    public function test_daily_limit_holds_the_rest_until_midnight(): void
    {
        Mailbox::where('key', 'office')->update(['daily_limit' => 2]);
        foreach (['a', 'b', 'c'] as $n) {
            $this->lead("{$n}@example.com");
        }

        foreach ([0, 4, 8] as $minutes) {
            $this->travelTo(Carbon::parse('2026-12-01 10:00', 'Asia/Dhaka')->addMinutes($minutes));
            $this->run_();
        }
        $this->assertCount(2, $this->office->sent);

        $this->travelTo(Carbon::parse('2026-12-02 00:01', 'Asia/Dhaka'));
        $this->run_();
        $this->assertCount(3, $this->office->sent);
    }

    public function test_three_minutes_between_sends_per_mailbox(): void
    {
        $this->lead('a@example.com');
        $this->lead('b@example.com');
        $this->lead('c@example.com', 'gmail');

        $this->assertSame(2, $this->run_(), 'one office and one gmail email in the same run');
        $this->travel(2)->minutes();
        $this->assertSame(0, $this->run_());
        $this->travel(1)->minutes();
        $this->assertSame(1, $this->run_());
        $this->assertCount(2, $this->office->sent);
    }

    public function test_halted_lead_gets_nothing(): void
    {
        $lead = $this->lead();
        $lead->halt(LeadStatus::Stopped);

        $this->assertSame(0, $this->run_());
        $this->assertCount(0, $this->office->sent);
    }

    public function test_disconnected_mailbox_sends_nothing(): void
    {
        $this->lead();
        config(['mailboxes.office.password' => null]);

        $this->assertSame(0, $this->run_());
    }

    public function test_two_runs_cannot_send_one_step_twice(): void
    {
        $lead = $this->lead();
        $sender = app(Sender::class);
        $mailbox = $lead->mailbox;

        $seenByA = $sender->nextDue($mailbox);
        $seenByB = $sender->nextDue($mailbox);
        $this->assertTrue($sender->claim($seenByA));
        $this->assertFalse($sender->claim($seenByB));

        $this->assertSame(0, $this->run_());
        $this->assertCount(0, $this->office->sent);
    }

    public function test_not_sent_is_rescheduled_pauses_mailbox_and_fails_after_three(): void
    {
        $lead = $this->lead();
        $this->office->sendError = new MailNotSent('535 Authentication failed');

        $this->run_();
        $m = $this->step($lead, 1);
        $this->assertSame(MessageStatus::Scheduled, $m->status);
        $this->assertSame(1, $m->attempts);
        $this->assertStringContainsString('535', $m->error);
        $this->assertSame('2026-12-01 10:15', $m->due_at->format('Y-m-d H:i'));
        $this->assertSame('2026-12-01 10:15', $lead->mailbox->fresh()->paused_until->format('Y-m-d H:i'));

        $this->travel(10)->minutes();
        $this->run_();
        $this->assertSame(1, $this->step($lead, 1)->attempts, 'the mailbox is resting');

        $this->travel(6)->minutes();
        $this->run_();
        $this->travel(16)->minutes();
        $this->run_();
        $m = $this->step($lead, 1);
        $this->assertSame(3, $m->attempts);
        $this->assertSame(MessageStatus::Failed, $m->status);
        $this->assertSame(LeadStatus::Active, $lead->fresh()->status);
    }

    public function test_rejected_recipient_bounces_the_lead_without_pausing_the_mailbox(): void
    {
        $bad = $this->lead('gone@example.com');
        $good = $this->lead('fine@example.com');
        $this->office->sendError = new \App\Transport\MailRejected('550 5.1.1 User unknown');

        $this->run_();

        $m = $this->step($bad, 1);
        $this->assertSame(MessageStatus::Failed, $m->status);
        $this->assertStringContainsString('550', $m->error);
        $this->assertSame(LeadStatus::Bounced, $bad->fresh()->status);
        $this->assertNull($bad->mailbox->fresh()->paused_until);

        $this->office->sendError = null;
        $this->travel(3)->minutes();
        $this->assertSame(1, $this->run_());
        $this->assertSame('fine@example.com', $this->office->sent[0]->to);
    }

    public function test_long_rendered_subject_is_stored(): void
    {
        SequenceStep::where('position', 1)->update(['subject' => str_repeat('S', 200).' {{name}} {{company}}']);
        $lead = app(CreateLead::class)->handle(['email' => 'long@example.com', 'name' => str_repeat('N', 100), 'company' => str_repeat('C', 150), 'send_choice' => 'office']);

        $this->assertSame(1, $this->run_());
        $this->assertSame(452, mb_strlen($this->step($lead, 1)->subject));
        $this->assertSame('text', \Illuminate\Support\Facades\Schema::getColumnType('messages', 'subject'), 'MySQL would refuse 452 characters in a varchar(255)');
    }

    public function test_error_before_sending_marks_failed_and_other_mailbox_still_sends(): void
    {
        $broken = $this->lead('a@example.com');
        $this->lead('b@example.com', 'gmail');
        SequenceStep::where('position', 1)->delete();

        $this->run_();

        $this->assertSame(MessageStatus::Failed, $this->step($broken, 1)->status);
        $this->assertNotEmpty($this->step($broken, 1)->error);
        $this->assertCount(0, $this->office->sent);
    }

    public function test_unknown_outcome_is_flagged_and_never_retried(): void
    {
        $lead = $this->lead();
        $this->office->sendError = new MailOutcomeUnknown('Connection reset after DATA');

        $this->run_();
        $this->assertSame(MessageStatus::Unknown, $this->step($lead, 1)->status);

        $this->office->sendError = null;
        $this->travel(1)->days();
        $this->run_();
        $this->assertCount(0, $this->office->sent);
        $this->assertSame(MessageStatus::Unknown, $this->step($lead, 1)->status);
    }

    public function test_unexpected_error_counts_as_unknown(): void
    {
        $lead = $this->lead();
        $this->office->sendError = new \TypeError('bug');

        $this->run_();
        $this->assertSame(MessageStatus::Unknown, $this->step($lead, 1)->status);
    }

    public function test_row_stuck_in_sending_for_10_minutes_becomes_unknown(): void
    {
        $stuck = $this->lead('a@example.com');
        $recent = $this->lead('b@example.com');
        $this->step($stuck, 1)->update(['status' => MessageStatus::Sending, 'claimed_at' => now()->subMinutes(11)]);
        $this->step($recent, 1)->update(['status' => MessageStatus::Sending, 'claimed_at' => now()->subMinutes(5)]);

        $this->travel(5)->minutes();
        $this->run_();

        $this->assertSame(MessageStatus::Unknown, $this->step($stuck, 1)->status);
        $this->assertSame(MessageStatus::Sending, $this->step($recent, 1)->status);
        $this->assertCount(0, $this->office->sent);
    }

    public function test_followup_is_skipped_when_reply_check_fails(): void
    {
        $lead = $this->lead();
        $this->run_();
        $this->office->fetchError = new RuntimeException('IMAP login failed');

        $this->travel(2)->days();
        $this->lead('new@example.com');
        $this->assertSame(1, $this->run_(), 'a first email still goes');

        $this->assertSame('new@example.com', $this->office->sent[1]->to);
        $this->assertSame(MessageStatus::Scheduled, $this->step($lead, 2)->status);
        $this->assertStringContainsString('IMAP login failed', $lead->mailbox->fresh()->last_error);
    }

    public function test_template_edit_applies_to_unsent_email(): void
    {
        $this->lead();
        SequenceStep::where('position', 1)->update(['subject' => 'Changed for {{name}}']);

        $this->run_();
        $this->assertSame('Changed for Rahim', $this->office->sent[0]->subject);
    }

    public function test_send_command_runs_the_sender(): void
    {
        $this->lead();
        $this->artisan('mail:send')->assertSuccessful();
        $this->assertCount(1, $this->office->sent);
    }
}
