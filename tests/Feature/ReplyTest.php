<?php

namespace Tests\Feature;

use App\Enums\LeadStatus;
use App\Enums\MessageStatus;
use App\Leads\CreateLead;
use App\Models\Lead;
use App\Models\Mailbox;
use App\Models\Message;
use App\Models\SequenceStep;
use App\Replies\ReplyProcessor;
use App\Replies\Sync;
use App\Sequence\Sender;
use App\Transport\GmailTransport;
use App\Transport\IncomingMail;
use App\Transport\OfficeTransport;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use RuntimeException;
use Tests\Support\FakeTransport;
use Tests\TestCase;

class ReplyTest extends TestCase
{
    use RefreshDatabase;

    private FakeTransport $office;

    private Lead $lead;

    private Message $first;

    private Mailbox $mailbox;

    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-12-01 10:00', 'Asia/Dhaka'));
        config(['mailboxes.office.password' => 'secret']);
        SequenceStep::where('position', 1)->update(['subject' => 'Hello', 'body' => 'One']);
        SequenceStep::where('position', 2)->update(['body' => 'Two']);
        SequenceStep::where('position', 3)->update(['body' => 'Three']);
        $this->office = new FakeTransport;
        $this->app->instance(OfficeTransport::class, $this->office);
        $this->app->instance(GmailTransport::class, new FakeTransport);

        $this->lead = app(CreateLead::class)->handle(['email' => 'buyer@example.com', 'name' => 'Rahim', 'send_choice' => 'office']);
        app(Sender::class)->run();
        $this->first = $this->lead->messages()->where('step', 1)->sole();
        $this->mailbox = $this->lead->mailbox;
    }

    private function mail(array $over = []): IncomingMail
    {
        $this->n++;

        return new IncomingMail(...$over + [
            'remoteId' => 'in-'.$this->n,
            'messageId' => "<reply{$this->n}@example.com>",
            'threadId' => null,
            'from' => 'buyer@example.com',
            'subject' => 'Re: Hello',
            'body' => 'Sounds good, tell me more.',
            'referencedIds' => [$this->first->message_id],
            'receivedAt' => CarbonImmutable::now(),
        ]);
    }

    private function process(IncomingMail $mail): ?Message
    {
        return app(ReplyProcessor::class)->process($this->mailbox, $mail);
    }

    public function test_reply_stops_sequence_and_is_unread(): void
    {
        $stored = $this->process($this->mail());

        $this->assertNotNull($stored);
        $this->assertSame('in', $stored->direction);
        $this->assertSame(MessageStatus::Received, $stored->status);
        $this->assertNull($stored->read_at);
        $this->assertFalse($stored->is_auto);
        $this->assertSame('Sounds good, tell me more.', $stored->body);
        $this->assertSame($this->lead->id, $stored->lead_id);
        $this->assertSame(LeadStatus::Replied, $this->lead->fresh()->status);
        $this->assertSame(
            ['sent', 'cancelled', 'cancelled'],
            $this->lead->messages()->whereNotNull('step')->orderBy('step')->pluck('status')->map->value->all(),
        );
    }

    public function test_matches_by_referenced_id_then_thread_then_sender(): void
    {
        $colleague = $this->process($this->mail(['from' => 'boss@example.com']));
        $this->assertSame($this->lead->id, $colleague?->lead_id, 'a colleague replying in the thread counts');

        $byThread = $this->process($this->mail(['from' => 'other@example.com', 'referencedIds' => [], 'threadId' => $this->first->thread_id]));
        $this->assertSame($this->lead->id, $byThread?->lead_id);

        $bySender = $this->process($this->mail(['from' => 'Buyer@Example.com', 'referencedIds' => [], 'subject' => 'Question']));
        $this->assertSame($this->lead->id, $bySender?->lead_id);
    }

    public function test_fresh_reply_to_the_other_mailbox_stops_the_lead(): void
    {
        $office = Mailbox::where('key', 'office')->sole();
        $gmail = Mailbox::where('key', 'gmail')->sole();
        $stored = app(ReplyProcessor::class)->process($gmail, $this->mail(['referencedIds' => [], 'subject' => 'Saw your email']));

        $this->assertSame($this->lead->id, $stored?->lead_id);
        $this->assertSame($gmail->id, $stored->mailbox_id);
        $this->assertNotSame($office->id, $gmail->id);
        $this->assertSame(LeadStatus::Replied, $this->lead->fresh()->status);
    }

    public function test_over_long_header_values_are_cut_to_fit(): void
    {
        $stored = $this->process($this->mail(['messageId' => '<'.str_repeat('x', 400).'@example.com>', 'subject' => str_repeat('S', 600)]));

        $this->assertNotNull($stored);
        $this->assertLessThanOrEqual(255, strlen($stored->message_id));
    }

    public function test_message_ids_without_brackets_still_match(): void
    {
        $stored = $this->process($this->mail(['from' => 'boss@example.com', 'referencedIds' => [trim($this->first->message_id, '<>')]]));
        $this->assertSame($this->lead->id, $stored?->lead_id);
    }

    public function test_unrelated_mail_is_not_stored(): void
    {
        $this->assertNull($this->process($this->mail(['from' => 'newsletter@shop.test', 'referencedIds' => []])));
        $this->assertSame(0, Message::where('direction', 'in')->count());
        $this->assertSame(LeadStatus::Active, $this->lead->fresh()->status);
    }

    public function test_own_outgoing_mail_is_ignored(): void
    {
        $this->assertNull($this->process($this->mail(['from' => 'Operations@Seaserviceint.com'])));
        $this->assertNull($this->process($this->mail(['from' => 'someone@example.com', 'messageId' => $this->first->message_id])));
        $this->assertSame(LeadStatus::Active, $this->lead->fresh()->status);
    }

    public function test_same_mail_twice_is_stored_once(): void
    {
        $mail = $this->mail();
        $this->process($mail);
        $this->assertNull($this->process($mail));
        $this->assertSame(1, Message::where('direction', 'in')->count());
    }

    public function test_a_stop_reply_unsubscribes_the_lead(): void
    {
        foreach (['STOP', 'stop.', "  Unsubscribe\n\nOn Mon, Seaserv wrote:\n> Dear team", 'Please remove me'] as $i => $body) {
            $this->lead->update(['status' => LeadStatus::Active]);
            $this->process($this->mail(['remoteId' => "stop-{$i}", 'messageId' => "<stop{$i}@example.com>", 'body' => $body]));
            $this->assertSame(LeadStatus::Unsubscribed, $this->lead->fresh()->status, $body);
        }
    }

    public function test_a_bounce_or_stop_reply_covers_every_lead_of_that_address(): void
    {
        $other = Lead::create([
            'email' => $this->lead->email, 'vessel' => 'MV Two', 'send_choice' => 'office', 'mailbox_id' => $this->lead->mailbox_id,
            'status' => LeadStatus::Active, 'unsubscribe_token' => str_repeat('b', 64),
        ]);

        $this->process($this->mail(['body' => 'STOP']));

        $this->assertSame(LeadStatus::Unsubscribed, $other->fresh()->status);
    }

    public function test_a_reply_that_only_mentions_stop_is_a_normal_reply(): void
    {
        $this->process($this->mail(['body' => "Please don't stop, send the PDA for MV Star."]));

        $this->assertSame(LeadStatus::Replied, $this->lead->fresh()->status);
    }

    public function test_out_of_office_is_stored_but_sequence_continues(): void
    {
        $stored = $this->process($this->mail(['isAutoReply' => true, 'body' => 'I am away until Monday.']));

        $this->assertTrue($stored->is_auto);
        $this->assertSame(LeadStatus::Active, $this->lead->fresh()->status);
        $this->assertSame(MessageStatus::Scheduled, $this->lead->messages()->where('step', 2)->sole()->status);
    }

    public function test_hard_bounce_marks_lead_bounced(): void
    {
        $stored = $this->process($this->mail([
            'from' => 'mailer-daemon@seaservint.com', 'referencedIds' => [], 'isBounce' => true,
            'bouncedAddress' => 'Buyer@example.com', 'subject' => 'Undelivered Mail Returned to Sender',
        ]));

        $this->assertTrue($stored->is_auto);
        $this->assertSame(LeadStatus::Bounced, $this->lead->fresh()->status);
        $this->assertSame(MessageStatus::Cancelled, $this->lead->messages()->where('step', 2)->sole()->status);
    }

    public function test_bounce_matched_by_thread(): void
    {
        $this->process($this->mail(['from' => 'mailer-daemon@googlemail.com', 'isBounce' => true]));
        $this->assertSame(LeadStatus::Bounced, $this->lead->fresh()->status);
    }

    public function test_address_fallbacks_only_match_leads_this_mailbox_has_emailed(): void
    {
        $notYet = app(CreateLead::class)->handle(['email' => 'later@example.com', 'send_choice' => 'office']);
        $gmail = Mailbox::where('key', 'gmail')->sole();

        $this->assertNull($this->process($this->mail([
            'from' => 'mailer-daemon@attacker.test', 'referencedIds' => [], 'isBounce' => true, 'bouncedAddress' => 'later@example.com',
        ])), 'a bounce for an address we never emailed is ignored');
        $this->assertNull(app(ReplyProcessor::class)->process($gmail, $this->mail([
            'from' => 'mailer-daemon@attacker.test', 'referencedIds' => [], 'isBounce' => true, 'bouncedAddress' => 'buyer@example.com',
        ])), 'a bounce in a mailbox that never emailed the lead is ignored');
        $this->assertNull($this->process($this->mail(['from' => 'later@example.com', 'referencedIds' => []])), 'a lead we never emailed is not matched by sender');

        $this->assertSame(LeadStatus::Active, $notYet->fresh()->status);
        $this->assertSame(LeadStatus::Active, $this->lead->fresh()->status);
    }

    public function test_delay_notice_does_not_bounce(): void
    {
        $this->process($this->mail(['from' => 'mailer-daemon@seaservint.com', 'isAutoReply' => true, 'subject' => 'Delivery delayed']));

        $this->assertSame(LeadStatus::Active, $this->lead->fresh()->status);
    }

    public function test_reply_after_finished_marks_replied(): void
    {
        $this->lead->update(['status' => LeadStatus::Finished]);
        $this->process($this->mail());
        $this->assertSame(LeadStatus::Replied, $this->lead->fresh()->status);
    }

    public function test_unsubscribed_lead_stays_unsubscribed(): void
    {
        $this->lead->halt(LeadStatus::Unsubscribed);
        $stored = $this->process($this->mail());

        $this->assertNotNull($stored, 'the reply is still kept');
        $this->assertSame(LeadStatus::Unsubscribed, $this->lead->fresh()->status);
    }

    public function test_sync_processes_mail_and_saves_cursor(): void
    {
        $this->office->inbox = [$this->mail()];

        app(Sync::class)->run($this->mailbox);

        $mb = $this->mailbox->fresh();
        $this->assertSame('cursor-1', $mb->sync_cursor);
        $this->assertSame('2026-12-01 10:00', $mb->last_synced_at->format('Y-m-d H:i'));
        $this->assertNull($mb->last_error);
        $this->assertSame(LeadStatus::Replied, $this->lead->fresh()->status);
    }

    public function test_failed_fetch_keeps_the_old_cursor(): void
    {
        $this->mailbox->update(['sync_cursor' => 'old']);
        $this->office->fetchError = new RuntimeException('IMAP login failed');

        try {
            app(Sync::class)->run($this->mailbox);
            $this->fail('expected the error to reach the caller');
        } catch (RuntimeException) {
        }

        $mb = $this->mailbox->fresh();
        $this->assertSame('old', $mb->sync_cursor);
        $this->assertStringContainsString('IMAP login failed', $mb->last_error);
    }

    public function test_reply_found_just_before_a_followup_stops_it(): void
    {
        $this->travel(2)->days();
        $this->office->inbox = [$this->mail()];

        $this->assertSame(0, app(Sender::class)->run());
        $this->assertCount(1, $this->office->sent);
        $this->assertSame(LeadStatus::Replied, $this->lead->fresh()->status);
    }

    public function test_sync_command_reads_every_connected_mailbox(): void
    {
        $this->office->inbox = [$this->mail()];
        $this->artisan('mail:sync')->assertSuccessful();
        $this->assertSame(LeadStatus::Replied, $this->lead->fresh()->status);
    }

    public function test_a_reply_stops_the_other_vessels_of_that_address_too(): void
    {
        $other = Lead::create([
            'email' => $this->lead->email, 'vessel' => 'MV Two', 'send_choice' => 'office', 'mailbox_id' => $this->lead->mailbox_id,
            'status' => LeadStatus::Active, 'unsubscribe_token' => str_repeat('c', 64),
        ]);
        $stopped = Lead::create([
            'email' => $this->lead->email, 'vessel' => 'MV Three', 'send_choice' => 'office', 'mailbox_id' => $this->lead->mailbox_id,
            'status' => LeadStatus::Stopped, 'unsubscribe_token' => str_repeat('d', 64),
        ]);

        $this->process($this->mail(['body' => 'Not interested, thanks.']));

        $this->assertSame(LeadStatus::Replied, $other->fresh()->status);
        $this->assertSame(LeadStatus::Stopped, $stopped->fresh()->status); // only running sequences are touched
    }

    public function test_a_written_opt_out_unsubscribes_but_the_quoted_footer_and_a_polite_no_do_not(): void
    {
        $footer = "\n\nOn Mon, 1 Dec 2026, Seaserv wrote:\n> One\n> --\n> If you would prefer not to receive further emails from us, simply reply \"STOP\".";
        $cases = [
            "Hi, we're not interested, please remove us from your list.".$footer => 'stop',
            "Kindly take me off your mailing list. Thanks" => 'stop',
            "Do not contact us again." => 'stop',
            "Thanks for the mail, we're not interested at the moment.".$footer => 'soft',
            "We already have a local agent in Chittagong, no thanks." => 'soft',
            "Please send the PDA for MV Star.".$footer => null,
            "Wrong person, please write to ops@example.com" => null,
            "Please remove our vessel MV Star from the line-up." => null,
            "Sounds good.\n\n-----Original Message-----\nFrom: Seaserv\nPlease remove me" => null,
        ];
        foreach ($cases as $body => $want) {
            $this->assertSame($want, ReplyProcessor::optOut($body), $body);
        }

        $this->process($this->mail(['body' => "Thanks, we're all set.".$footer]));
        $this->assertSame(LeadStatus::Replied, $this->lead->fresh()->status, 'a polite no is only flagged');
        $this->actingAs(\App\Models\User::factory()->create());
        $this->get("/replies/{$this->lead->id}")->assertOk()->assertSee('sounds like a no');
        $this->post("/replies/{$this->lead->id}/unsubscribe")->assertRedirect()->assertSessionHas('status');
        $this->assertSame(LeadStatus::Unsubscribed, $this->lead->fresh()->status);

        $again = app(CreateLead::class);
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        $again->handle(['email' => 'buyer@example.com', 'vessel' => 'MV Next', 'send_choice' => 'office']);
    }
}
