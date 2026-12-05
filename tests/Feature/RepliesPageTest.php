<?php

namespace Tests\Feature;

use App\Enums\MessageStatus;
use App\Leads\CreateLead;
use App\Models\Lead;
use App\Models\Mailbox;
use App\Models\Message;
use App\Models\SequenceStep;
use App\Models\User;
use App\Replies\ReplyProcessor;
use App\Sequence\Sender;
use App\Transport\GmailTransport;
use App\Transport\IncomingMail;
use App\Transport\MailNotSent;
use App\Transport\MailOutcomeUnknown;
use App\Transport\OfficeTransport;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Support\FakeTransport;
use Tests\TestCase;

class RepliesPageTest extends TestCase
{
    use RefreshDatabase;

    private FakeTransport $office;

    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-12-01 10:00', 'Asia/Dhaka'));
        config(['mailboxes.office.password' => 'secret']);
        SequenceStep::where('position', 1)->update(['subject' => 'Hello', 'body' => 'First email']);
        SequenceStep::where('position', 2)->update(['body' => 'Two']);
        SequenceStep::where('position', 3)->update(['body' => 'Three']);
        $this->office = new FakeTransport;
        $this->app->instance(OfficeTransport::class, $this->office);
        $this->app->instance(GmailTransport::class, new FakeTransport);
        $this->actingAs(User::factory()->create());
    }

    private function leadWithFirstEmail(string $email): Lead
    {
        $lead = app(CreateLead::class)->handle(['email' => $email, 'name' => 'Rahim', 'send_choice' => 'office']);
        $this->travel(4)->minutes();
        app(Sender::class)->run();

        return $lead;
    }

    private function reply(Lead $lead, array $over = []): Message
    {
        $this->n++;
        $first = $lead->messages()->where('step', 1)->sole();

        return app(ReplyProcessor::class)->process($lead->mailbox, new IncomingMail(...$over + [
            'remoteId' => 'in-'.$this->n,
            'messageId' => "<reply{$this->n}@example.com>",
            'threadId' => null,
            'from' => $lead->email,
            'subject' => 'Re: Hello',
            'body' => 'Interested!',
            'referencedIds' => [$first->message_id],
            'receivedAt' => CarbonImmutable::now(),
        ]));
    }

    public function test_guest_cannot_open_replies(): void
    {
        auth()->logout();
        $this->get('/replies')->assertRedirect('/login');
    }

    public function test_inbox_shows_unread_replies_on_top_and_counts_them_in_the_menu(): void
    {
        $call = app(\App\Leads\CreateVesselCall::class)->handle(['vessel' => 'MV Star', 'eta' => '2026-12-09 08:00', 'contacts' => [['email' => 'unread@example.com']]]);
        $this->travel(4)->minutes();
        app(Sender::class)->run();
        $unread = $call->leads()->sole();
        $read = $this->leadWithFirstEmail('read@example.com');
        $auto = $this->leadWithFirstEmail('away@example.com');
        $old = $this->reply($read, ['remoteId' => 'INBOX:7:11', 'subject' => 'Old answer']);
        $old->update(['read_at' => now()]);
        $new = $this->reply($unread, ['remoteId' => 'INBOX:7:12', 'body' => 'Call me']);
        $this->reply($auto, ['isAutoReply' => true]);
        $this->reply($read, ['remoteId' => '[Gmail]/Spam:7:13'])->update(['read_at' => now()]); // the same number in another folder is another email
        $this->office->inboxPage = ['mails' => [
            ['id' => '13', 'from' => 'news@shop.test', 'subject' => 'Plain mail', 'date' => null],
            ['id' => '12', 'from' => 'unread@example.com', 'subject' => 'Live copy of the unread reply', 'date' => null],
            ['id' => '11', 'from' => 'read@example.com', 'subject' => 'Old answer', 'date' => null],
        ], 'next' => null];

        $this->get('/replies')->assertRedirect('/inbox');
        $this->get('/inbox/office')->assertOk()
            ->assertSee('Inbox (1)')->assertDontSee('>Replies<', false)
            ->assertSeeInOrder(['Unread replies (1)', 'MV Star · General', 'Call me', 'Plain mail', 'Old answer'])
            ->assertDontSee('Live copy of the unread reply')->assertDontSee('away@example.com')
            ->assertSee(route('replies.show', $read), false)   // a read reply in the live list opens its conversation
            ->assertSee(route('inbox.show', ['mailbox' => 'office', 'id' => '13']), false);

        $this->get("/replies/{$unread->id}")->assertOk()->assertSee('MV Star')->assertSee('← Inbox');
        $this->assertNotNull($new->fresh()->read_at);
        $this->get('/inbox/office')->assertDontSee('Unread replies (')->assertDontSee('Inbox (')->assertSee('Live copy of the unread reply');
    }

    public function test_opening_a_thread_marks_it_read(): void
    {
        $lead = $this->leadWithFirstEmail('buyer@example.com');
        $reply = $this->reply($lead);

        $this->get("/replies/{$lead->id}")->assertOk()->assertSeeInOrder(['First email', 'Interested!']);

        $this->assertNotNull($reply->fresh()->read_at);
    }

    public function test_script_in_a_reply_is_escaped(): void
    {
        $lead = $this->leadWithFirstEmail('buyer@example.com');
        $this->reply($lead, ['body' => '<script>alert(1)</script>', 'subject' => '<img src=x onerror=alert(1)>']);

        $this->get("/replies/{$lead->id}")->assertOk()
            ->assertDontSee('<script>alert(1)</script>', false)
            ->assertDontSee('<img src=x', false)
            ->assertSee('&lt;script&gt;', false);
        $this->get('/inbox/office')->assertDontSee('<script>alert(1)</script>', false);
    }

    public function test_answer_uses_the_receiving_mailbox_sender_and_thread(): void
    {
        $lead = $this->leadWithFirstEmail('buyer@example.com');
        $first = $lead->messages()->where('step', 1)->sole();
        $reply = $this->reply($lead, ['from' => 'boss@example.com']);

        $this->post("/replies/{$lead->id}", ['body' => 'Thanks, here are the details.'])
            ->assertRedirect("/replies/{$lead->id}")->assertSessionHas('status');

        $mail = end($this->office->sent);
        $this->assertSame('boss@example.com', $mail->to);
        $this->assertSame('Re: Hello', $mail->subject);
        $this->assertSame('Thanks, here are the details.', $mail->body);
        $this->assertSame($reply->message_id, $mail->inReplyTo);
        $this->assertSame([$first->message_id, $reply->message_id], $mail->references);
        $this->assertSame($first->thread_id, $mail->threadId);
        $this->assertNull($mail->unsubscribeUrl);

        $stored = $lead->messages()->where('direction', 'out')->whereNull('step')->sole();
        $this->assertSame(MessageStatus::Sent, $stored->status);
        $this->assertSame('operations@seaserviceint.com', $stored->from_address);
        $this->assertSame($mail->messageId, $stored->message_id);
    }

    public function test_subject_without_re_gets_one(): void
    {
        $lead = $this->leadWithFirstEmail('buyer@example.com');
        $this->reply($lead, ['subject' => 'Question about prices']);

        $this->post("/replies/{$lead->id}", ['body' => 'Sure.']);

        $this->assertSame('Re: Question about prices', end($this->office->sent)->subject);
    }

    public function test_same_answer_within_a_minute_is_not_sent_twice(): void
    {
        $lead = $this->leadWithFirstEmail('buyer@example.com');
        $this->reply($lead);

        $this->post("/replies/{$lead->id}", ['body' => 'Hello again']);
        $this->post("/replies/{$lead->id}", ['body' => 'Hello again'])->assertSessionHasErrors('body');
        $this->travel(61)->seconds();
        $this->post("/replies/{$lead->id}", ['body' => 'Hello again'])->assertSessionHasNoErrors();

        $this->assertSame(2, $lead->messages()->where('direction', 'out')->whereNull('step')->count());
    }

    public function test_failed_answer_keeps_the_typed_text_and_shows_why(): void
    {
        $lead = $this->leadWithFirstEmail('buyer@example.com');
        $this->reply($lead);
        $this->office->sendError = new MailNotSent('535 Authentication failed');

        $this->from("/replies/{$lead->id}")->post("/replies/{$lead->id}", ['body' => 'My long answer'])
            ->assertRedirect("/replies/{$lead->id}")
            ->assertSessionHas('error', fn ($e) => str_contains($e, '535'))
            ->assertSessionHasInput('body', 'My long answer');

        $this->assertSame(0, $lead->messages()->where('direction', 'out')->whereNull('step')->count());
    }

    public function test_unclear_answer_is_kept_and_flagged(): void
    {
        $lead = $this->leadWithFirstEmail('buyer@example.com');
        $this->reply($lead);
        $this->office->sendError = new MailOutcomeUnknown('connection reset');

        $this->from("/replies/{$lead->id}")->post("/replies/{$lead->id}", ['body' => 'Answer'])
            ->assertSessionHas('error', fn ($e) => str_contains($e, 'may have been sent'))
            ->assertSessionHasInput('body', 'Answer');

        $this->assertSame(MessageStatus::Unknown, $lead->messages()->where('direction', 'out')->whereNull('step')->sole()->status);
    }

    public function test_answer_does_not_count_against_the_daily_limit(): void
    {
        Mailbox::where('key', 'office')->update(['daily_limit' => 1]);
        $lead = $this->leadWithFirstEmail('buyer@example.com');
        $this->reply($lead);

        $this->post("/replies/{$lead->id}", ['body' => 'Answer'])->assertSessionHasNoErrors();

        $this->assertCount(2, $this->office->sent);
        app(CreateLead::class)->handle(['email' => 'next@example.com', 'send_choice' => 'office']);
        $this->travel(4)->minutes();
        $this->assertSame(0, app(Sender::class)->run(), 'the limit of 1 was used by the sequence email only');
        $this->travelTo(Carbon::parse('2026-12-02 00:05', 'Asia/Dhaka'));
        $this->assertSame(1, app(Sender::class)->run());
    }

    public function test_empty_answer_is_refused(): void
    {
        $lead = $this->leadWithFirstEmail('buyer@example.com');
        $this->reply($lead);

        $this->post("/replies/{$lead->id}", ['body' => '   '])->assertSessionHasErrors('body');
        $this->assertCount(1, $this->office->sent);
    }

    public function test_lead_without_a_reply_cannot_be_answered(): void
    {
        $lead = $this->leadWithFirstEmail('buyer@example.com');

        $this->post("/replies/{$lead->id}", ['body' => 'Hi'])->assertSessionHasErrors('body');
        $this->assertCount(1, $this->office->sent);
    }
}
