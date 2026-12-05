<?php

namespace Tests\Feature;

use App\Enums\LeadStatus;
use App\Enums\MessageStatus;
use App\Leads\CreateLead;
use App\Models\Lead;
use App\Models\Mailbox;
use App\Models\Message;
use App\Models\SequenceStep;
use App\Models\User;
use App\Sequence\Sender;
use App\Transport\GmailTransport;
use App\Transport\OfficeTransport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use RuntimeException;
use Tests\Support\FakeTransport;
use Tests\TestCase;

class ControlTest extends TestCase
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
    }

    private function lead(string $email = 'buyer@example.com'): Lead
    {
        return app(CreateLead::class)->handle(['email' => $email, 'name' => 'Rahim', 'send_choice' => 'office']);
    }

    private function step(Lead $lead, int $n): Message
    {
        return $lead->messages()->where('step', $n)->sole();
    }

    private function signIn(): void
    {
        $this->actingAs(User::factory()->create());
    }

    public function test_opening_unsubscribe_link_changes_nothing(): void
    {
        $lead = $this->lead();

        $this->get("/unsubscribe/{$lead->unsubscribe_token}")->assertOk()
            ->assertSee('Unsubscribe')
            ->assertDontSee('buyer@example.com');

        $this->assertSame(LeadStatus::Active, $lead->fresh()->status);
    }

    public function test_posting_it_unsubscribes_and_cancels(): void
    {
        $lead = $this->lead();

        $this->post("/unsubscribe/{$lead->unsubscribe_token}")->assertOk()->assertSee('no more emails');

        $this->assertSame(LeadStatus::Unsubscribed, $lead->fresh()->status);
        $this->assertSame(MessageStatus::Cancelled, $this->step($lead, 1)->status);
        $this->get("/unsubscribe/{$lead->unsubscribe_token}")->assertSee('already unsubscribed');
    }

    public function test_one_click_unsubscribe_from_the_mail_app_works_without_a_session(): void
    {
        $lead = $this->lead();

        $this->call('POST', "/unsubscribe/{$lead->unsubscribe_token}", ['List-Unsubscribe' => 'One-Click'])->assertOk();

        $this->assertSame(LeadStatus::Unsubscribed, $lead->fresh()->status);
        $this->assertContains('unsubscribe/*', app(\Illuminate\Foundation\Http\Middleware\PreventRequestForgery::class)->getExcludedPaths());
    }

    public function test_unknown_token_is_404(): void
    {
        $this->get('/unsubscribe/'.str_repeat('x', 64))->assertNotFound();
        $this->post('/unsubscribe/'.str_repeat('x', 64))->assertNotFound();
    }

    public function test_stop_button_cancels_remaining_emails(): void
    {
        $this->signIn();
        $lead = $this->lead();
        app(Sender::class)->run();

        $this->post("/leads/{$lead->id}/stop")->assertRedirect()->assertSessionHas('status');

        $this->assertSame(LeadStatus::Stopped, $lead->fresh()->status);
        $this->assertSame(['sent', 'cancelled', 'cancelled'], $lead->messages()->orderBy('step')->pluck('status')->map->value->all());
    }

    public function test_retry_puts_a_failed_email_back_in_the_queue(): void
    {
        $this->signIn();
        $lead = $this->lead();
        $this->step($lead, 1)->update(['status' => MessageStatus::Failed, 'attempts' => 3, 'error' => 'refused', 'due_at' => now()->subDay()]);

        $this->post('/messages/'.$this->step($lead, 1)->id.'/retry')->assertRedirect()->assertSessionHas('status');

        $m = $this->step($lead, 1);
        $this->assertSame(MessageStatus::Scheduled, $m->status);
        $this->assertSame(0, $m->attempts);
        $this->assertNull($m->error);
        $this->assertSame('2026-12-01 10:00', $m->due_at->format('Y-m-d H:i'));
        $this->assertSame(1, app(Sender::class)->run());
    }

    public function test_mark_sent_schedules_the_next_step(): void
    {
        $this->signIn();
        $lead = $this->lead();
        $this->step($lead, 1)->update(['status' => MessageStatus::Unknown, 'claimed_at' => now(), 'message_id' => '<x@seaservint.com>']);

        $this->post('/messages/'.$this->step($lead, 1)->id.'/mark-sent')->assertRedirect();

        $this->assertSame(MessageStatus::Sent, $this->step($lead, 1)->status);
        $this->assertSame('2026-12-01 10:00', $this->step($lead, 1)->sent_at->format('Y-m-d H:i'));
        $this->assertSame('2026-12-03 10:00', $this->step($lead, 2)->due_at->format('Y-m-d H:i'));
    }

    public function test_retry_and_mark_sent_for_failed_or_unknown_only(): void
    {
        $this->signIn();
        $lead = $this->lead();
        app(Sender::class)->run();
        $sent = $this->step($lead, 1);
        $scheduled = $this->step($lead, 2);

        $this->post("/messages/{$sent->id}/retry")->assertSessionHas('error');
        $this->post("/messages/{$scheduled->id}/mark-sent")->assertSessionHas('error');

        $this->assertSame(MessageStatus::Sent, $sent->fresh()->status);
        $this->assertSame(MessageStatus::Scheduled, $scheduled->fresh()->status);
        $this->assertCount(1, $this->office->sent);
    }

    public function test_retry_needs_an_active_lead(): void
    {
        $this->signIn();
        $lead = $this->lead();
        $this->step($lead, 1)->update(['status' => MessageStatus::Failed]);
        $lead->halt(LeadStatus::Stopped);

        $this->post('/messages/'.$this->step($lead, 1)->id.'/retry')->assertSessionHas('error');
        $this->assertSame(MessageStatus::Failed, $this->step($lead, 1)->status);
    }

    public function test_dashboard_counts_active_sent_today_waiting_replies_and_failures(): void
    {
        $this->signIn();
        $a = $this->lead('a@example.com');
        $b = $this->lead('b@example.com');
        app(Sender::class)->run();
        $this->step($b, 1)->update(['status' => MessageStatus::Unknown, 'error' => 'connection reset']);
        $a->messages()->create(['mailbox_id' => $a->mailbox_id, 'direction' => 'in', 'status' => MessageStatus::Received, 'body' => 'hi', 'received_at' => now()]);
        $a->messages()->create(['mailbox_id' => $a->mailbox_id, 'direction' => 'in', 'status' => MessageStatus::Received, 'body' => 'away', 'is_auto' => true, 'received_at' => now()]);
        $a->halt(LeadStatus::Replied);

        $this->get('/')->assertOk()
            ->assertViewHas('counts', ['active' => 1, 'sentToday' => 1, 'waitingReplies' => 1, 'problems' => 1])
            ->assertSee('b@example.com')
            ->assertSee('connection reset');
    }

    public function test_dashboard_counts_only_problems_it_can_list(): void
    {
        $this->signIn();
        $a = $this->lead('a@example.com');
        // An unclear one-off email or Replies answer (no step): shown when sent, not a lasting Dashboard problem.
        $a->messages()->create(['mailbox_id' => $a->mailbox_id, 'direction' => 'out', 'status' => MessageStatus::Unknown, 'error' => 'connection lost']);

        $this->get('/')->assertOk()->assertViewHas('counts', fn ($c) => $c['problems'] === 0);
    }

    public function test_dashboard_warns_when_a_mailbox_is_disconnected_or_not_synced_for_30_minutes(): void
    {
        $this->signIn();
        Mailbox::where('key', 'office')->update(['last_synced_at' => now()->subMinutes(31)]);

        $this->get('/')->assertOk()
            ->assertSee('Gmail is not connected')
            ->assertSee('Office has not been checked for replies for 31 minutes');

        Mailbox::where('key', 'office')->update(['last_synced_at' => now()->subMinutes(5)]);
        $this->get('/')->assertDontSee('Office has not been checked');
    }

    public function test_mailbox_test_button_reports_the_result(): void
    {
        $this->signIn();
        $office = Mailbox::where('key', 'office')->sole();

        $this->post("/settings/mailboxes/{$office->id}/test")->assertRedirect('/settings/other')->assertSessionHas('status');

        $this->office->testError = new RuntimeException('Reading (IMAP): login failed');
        $this->post("/settings/mailboxes/{$office->id}/test")->assertSessionHas('error', fn ($e) => str_contains($e, 'login failed'));
    }

    public function test_leads_can_be_filtered_by_status(): void
    {
        $this->signIn();
        $this->lead('a@example.com');
        $this->lead('b@example.com')->halt(LeadStatus::Stopped);

        $this->get('/leads?status=stopped')->assertOk()->assertSee('b@example.com')->assertDontSee('aria-label="Export a@example.com"', false);
        $this->get('/leads?status=nonsense')->assertOk()->assertSee('a@example.com')->assertSee('b@example.com');
    }

    public function test_stop_confirmation_cannot_run_script_from_an_email_address(): void
    {
        $this->signIn();
        $this->lead("a'+alert`1`+'@example.com");

        $this->get('/leads')->assertOk()->assertDontSee("to a'+alert", false)->assertDontSee('to a&#039;+alert', false);
    }

    public function test_leads_list_shows_problem_emails_with_actions(): void
    {
        $this->signIn();
        $lead = $this->lead();
        $this->step($lead, 1)->update(['status' => MessageStatus::Unknown, 'error' => 'connection reset']);

        $this->get('/leads')->assertOk()->assertSee('connection reset')->assertDontSee('Next: email 2')
            ->assertSee('/messages/'.$this->step($lead, 1)->id.'/retry', false)
            ->assertSee('/messages/'.$this->step($lead, 1)->id.'/mark-sent', false);
    }
}
