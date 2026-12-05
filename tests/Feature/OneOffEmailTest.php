<?php

namespace Tests\Feature;

use App\Enums\LeadStatus;
use App\Enums\MessageStatus;
use App\Leads\CreateLead;
use App\Leads\CreateVesselCall;
use App\Models\Department;
use App\Models\Lead;
use App\Models\Message;
use App\Models\SequenceStep;
use App\Models\User;
use App\Replies\ReplyProcessor;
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

class OneOffEmailTest extends TestCase
{
    use RefreshDatabase;

    private FakeTransport $office;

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
        $this->actingAs(User::factory()->create());
    }

    private function send(array $over = [])
    {
        return $this->from('/leads')->post('/emails', $over + [
            'mailbox' => 'office', 'to' => 'Captain@Ocean.test', 'company' => 'Ocean Line', 'department_id' => '',
            'subject' => 'Bunker supply at Mongla', 'body' => "Dear Ocean Line team,\n\nQuote attached.",
        ]);
    }

    public function test_popup_is_on_the_leads_page_and_the_old_page_is_gone(): void
    {
        $lead = app(CreateLead::class)->handle(['email' => 'captain@ocean.test', 'send_choice' => 'office']);
        $this->get('/leads')->assertOk()->assertSee('Custom email')->assertSee('id="email_dialog"', false)
            ->assertSee('data-email="'.$lead->id.'" data-to="captain@ocean.test"', false)
            ->assertSee('<option value="captain@ocean.test">', false)
            ->assertDontSee('New email')->assertDontSee('name="mailbox"', false); // one connected mailbox: no choice to make
        $this->get('/emails/new')->assertNotFound();
    }

    public function test_a_new_address_is_not_listed_on_leads_and_the_mailbox_is_picked(): void
    {
        $this->from('/leads')->post('/emails', ['to' => 'new@ocean.test', 'subject' => 'Hi', 'body' => 'Text'])
            ->assertRedirect('/leads')->assertSessionHas('status', 'Sent to new@ocean.test from Office.');
        $this->assertSame(LeadStatus::Manual, Lead::sole()->status);
        $this->get('/leads')->assertDontSee('aria-label="Export new@ocean.test"', false)->assertDontSee('<option value="new@ocean.test">', false)->assertDontSee('status=manual')->assertDontSee('One-off email');
    }

    public function test_email_button_writes_to_that_contact_of_that_vessel(): void
    {
        $call = app(CreateVesselCall::class)->handle(['vessel' => 'MV Star', 'eta' => '2026-12-09 08:00', 'contacts' => [['email' => 'ops@star.test']]]);
        $again = app(CreateVesselCall::class)->handle(['vessel' => 'MV Moon', 'eta' => '2026-12-09 08:00', 'contacts' => [['email' => 'ops@star.test']]]);
        $first = $call->leads()->sole();

        $this->send(['lead_id' => (string) $first->id, 'to' => 'someone-else@x.test'])->assertSessionHas('status', 'Sent to ops@star.test from Office.');

        $this->assertSame('ops@star.test', $this->office->sent[0]->to);
        $this->assertSame(1, $first->messages()->whereNull('step')->count());
        $this->assertSame(0, $again->leads()->sole()->messages()->whereNull('step')->count());
        $this->assertSame([LeadStatus::Active, null], [$first->fresh()->status, $first->fresh()->department_id]);
        $this->assertSame(3, $first->messages()->where('status', MessageStatus::Scheduled->value)->count());

        $this->send(['lead_id' => '999999'])->assertSessionHasErrors('to');
        $first->unsubscribe();
        $this->send(['to' => 'ops@star.test', 'subject' => 'Again'])->assertSessionHasErrors('to');
    }

    public function test_new_address_becomes_a_manual_lead_and_the_email_is_sent(): void
    {
        $ops = Department::create(['name' => 'Operations']);

        $this->send(['department_id' => (string) $ops->id])->assertRedirect('/leads')->assertSessionHas('status', 'Sent to captain@ocean.test from Office.');

        $lead = Lead::sole();
        $this->assertSame(['captain@ocean.test', 'Ocean Line', $ops->id, LeadStatus::Manual, 'office'],
            [$lead->email, $lead->company, $lead->department_id, $lead->status, $lead->send_choice]);
        $message = Message::sole();
        $this->assertSame([MessageStatus::Sent, null, 'out', 'Bunker supply at Mongla'],
            [$message->status, $message->step, $message->direction, $message->subject]);
        $this->assertCount(1, $this->office->sent);
        $mail = $this->office->sent[0];
        $this->assertSame('captain@ocean.test', $mail->to);
        $this->assertSame("Dear Ocean Line team,\n\nQuote attached.\n\n--\nIf you would prefer not to receive further emails from us, simply reply \"STOP\".", $mail->body);
        $this->assertSame(route('unsubscribe', $lead->unsubscribe_token), $mail->unsubscribeUrl);
    }

    public function test_existing_active_lead_keeps_its_sequence(): void
    {
        $lead = app(CreateLead::class)->handle(['email' => 'captain@ocean.test', 'send_choice' => 'office']);

        $this->send()->assertSessionHasNoErrors();

        $lead->refresh();
        $this->assertSame(LeadStatus::Active, $lead->status);
        $this->assertSame('Ocean Line', $lead->company); // was empty, filled from the form
        $this->assertSame(3, $lead->messages()->where('status', MessageStatus::Scheduled->value)->count());
        $this->assertSame(1, $lead->messages()->whereNull('step')->where('status', MessageStatus::Sent->value)->count());

        $this->travel(2)->minutes();
        $this->send(['company' => 'Other Name', 'body' => 'Second note'])->assertSessionHasNoErrors();
        $this->assertSame('Ocean Line', $lead->fresh()->company); // a company already set is kept
    }

    public function test_unsubscribed_or_bounced_lead_is_refused(): void
    {
        foreach ([LeadStatus::Unsubscribed, LeadStatus::Bounced] as $i => $status) {
            Lead::query()->delete();
            $lead = app(CreateLead::class)->handle(['email' => 'captain@ocean.test', 'send_choice' => 'office']);
            $lead->halt($status);

            $this->send()->assertSessionHasErrors('to');
        }
        $this->assertCount(0, $this->office->sent);
    }

    public function test_refused_send_leaves_no_row_and_no_new_lead(): void
    {
        $this->office->sendError = new MailNotSent('550 mailbox unavailable');

        $this->send()->assertSessionHas('error', 'Not sent: 550 mailbox unavailable');
        $this->assertSame(0, Lead::count());
        $this->assertSame(0, Message::count());
        $this->assertSame('Bunker supply at Mongla', session()->getOldInput('subject'));
    }

    public function test_unclear_outcome_is_kept_as_unknown(): void
    {
        $this->office->sendError = new MailOutcomeUnknown('connection lost');

        $this->send()->assertSessionHas('error');
        $this->assertSame(MessageStatus::Unknown, Message::sole()->status);
        $this->assertSame(LeadStatus::Manual, Lead::sole()->status);
    }

    public function test_same_email_twice_within_a_minute_is_refused(): void
    {
        $this->send()->assertSessionHasNoErrors();
        $this->send()->assertSessionHasErrors(['body' => 'This email was just sent.']);
        $this->assertCount(1, $this->office->sent);
    }

    public function test_unconnected_mailbox_and_bad_input_are_refused(): void
    {
        $this->send(['mailbox' => 'gmail'])->assertSessionHasErrors('mailbox');
        $this->send(['to' => 'operations@seaserviceint.com'])->assertSessionHasErrors('to');
        $this->send(['to' => 'john@gmailcom'])->assertSessionHasErrors('to');
        $this->send(['subject' => "Hi\r\nBcc: x@evil.test"])->assertSessionHasErrors('subject');
        $this->send(['department_id' => '999'])->assertSessionHasErrors('department_id');
        $this->assertCount(0, $this->office->sent);
        $this->assertSame(0, Lead::count());
    }

    public function test_reply_to_a_one_off_email_shows_in_the_inbox(): void
    {
        $this->send()->assertSessionHasNoErrors();
        $lead = Lead::sole();
        $sent = Message::sole();

        app(ReplyProcessor::class)->process($lead->mailbox, new IncomingMail(
            remoteId: 'in-1', messageId: '<r1@ocean.test>', threadId: null, from: 'captain@ocean.test',
            subject: 'Re: Bunker supply at Mongla', body: 'Send the price', referencedIds: [$sent->message_id],
            receivedAt: CarbonImmutable::now(),
        ));

        $this->assertSame(LeadStatus::Manual, $lead->fresh()->status); // stays hidden on Leads
        $this->get('/leads')->assertDontSee('aria-label="Export captain@ocean.test"', false);
        $this->get('/inbox/office')->assertOk()->assertSee('Unread replies (1)')->assertSee('captain@ocean.test')->assertSee('Send the price');
    }

    public function test_duplicate_guard_matches_text_with_backslashes_and_percent_signs(): void
    {
        $body = "Rates in C:\Shared\rates.xlsx, 100% sure";
        $this->send(['body' => $body])->assertSessionHasNoErrors();
        $this->send(['body' => $body])->assertSessionHasErrors(['body' => 'This email was just sent.']);
        $this->send(['body' => 'Rates'])->assertSessionHasNoErrors(); // a prefix of an earlier text is not a duplicate
        $this->assertCount(2, $this->office->sent);
    }

    public function test_a_manual_lead_that_replied_still_shows_as_one_off(): void
    {
        $this->send()->assertSessionHasNoErrors();
        Lead::sole()->update(['status' => LeadStatus::Replied]);
        $this->get('/leads')->assertOk()->assertSee('One-off email')->assertDontSee('0 of 3 sent');
    }
}
