<?php

namespace Tests\Feature;

use App\Enums\LeadStatus;
use App\Enums\MessageStatus;
use App\Models\Lead;
use App\Models\Mailbox;
use App\Models\SequenceStep;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class LeadTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::factory()->create());
        $this->travelTo(Carbon::parse('2026-12-01 10:00', 'Asia/Dhaka'));
    }

    private function connectBoth(): void
    {
        config(['mailboxes.office.password' => 'secret']);
        Mailbox::where('key', 'gmail')->update(['secret' => encrypt('refresh-token', false)]);
    }

    private function writeTemplates(): void
    {
        SequenceStep::where('position', 1)->update(['subject' => 'Hello {{name}}', 'body' => 'Body one']);
        SequenceStep::where('position', 2)->update(['body' => 'Body two']);
        SequenceStep::where('position', 3)->update(['body' => 'Body three']);
    }

    private function addLead(array $data = [])
    {
        $data += ['email' => 'buyer@example.com', 'company' => 'Acme', 'send_choice' => 'both'];

        return $this->post('/leads', ['leads' => "{$data['email']}	{$data['company']}		".($data['send_choice'] === 'both' ? 'auto' : $data['send_choice'])]);
    }

    public function test_mailboxes_and_steps_are_seeded(): void
    {
        $this->assertSame(['agency', 'gmail', 'office'], Mailbox::orderBy('key')->pluck('key')->all());
        $this->assertSame([0, 2, 4], SequenceStep::forSet(null)->orderBy('position')->pluck('day_offset')->all());
        $this->assertSame(40, Mailbox::first()->daily_limit);
    }

    public function test_new_lead_gets_three_scheduled_emails(): void
    {
        $this->connectBoth();
        $this->writeTemplates();

        $this->addLead()->assertRedirect('/leads')->assertSessionHasNoErrors();

        $lead = Lead::sole();
        $this->assertSame(LeadStatus::Active, $lead->status);
        $this->assertSame('buyer@example.com', $lead->email);
        $this->assertSame(64, strlen($lead->unsubscribe_token));
        $messages = $lead->messages()->orderBy('step')->get();
        $this->assertSame([1, 2, 3], $messages->pluck('step')->all());
        $this->assertSame(
            ['2026-12-01 10:00', '2026-12-03 10:00', '2026-12-05 10:00'],
            $messages->map(fn ($m) => $m->due_at->format('Y-m-d H:i'))->all(),
        );
        foreach ($messages as $m) {
            $this->assertSame(MessageStatus::Scheduled, $m->status);
            $this->assertSame('out', $m->direction);
            $this->assertSame($lead->mailbox_id, $m->mailbox_id);
        }
    }

    public function test_both_alternates_between_mailboxes(): void
    {
        $this->connectBoth();
        $this->writeTemplates();

        foreach (['a', 'b', 'c', 'd'] as $n) {
            $this->addLead(['email' => "{$n}@example.com"])->assertSessionHasNoErrors();
        }

        $this->assertSame(
            ['gmail', 'office', 'gmail', 'office'],
            Lead::orderBy('id')->with('mailbox')->get()->map(fn ($l) => $l->mailbox->key)->all(),
        );
    }

    public function test_all_takes_turns_over_three_mailboxes(): void
    {
        $this->connectBoth();
        config(['mailboxes.agency.password' => 'secret']);
        $this->writeTemplates();

        foreach (['a', 'b', 'c', 'd'] as $n) {
            $this->addLead(['email' => "{$n}@example.com"])->assertSessionHasNoErrors();
        }
        $this->addLead(['email' => 'e@example.com', 'send_choice' => 'agency'])->assertSessionHasNoErrors();

        $this->assertSame(
            ['gmail', 'office', 'agency', 'gmail', 'agency'],
            Lead::orderBy('id')->with('mailbox')->get()->map(fn ($l) => $l->mailbox->key)->all(),
        );
    }

    public function test_a_lead_set_to_one_mailbox_does_not_break_the_alternation(): void
    {
        $this->connectBoth();
        $this->writeTemplates();

        $this->addLead(['email' => 'a@example.com']);
        $this->addLead(['email' => 'b@example.com', 'send_choice' => 'gmail']);
        $this->addLead(['email' => 'c@example.com']);

        $this->assertSame(
            ['gmail', 'gmail', 'office'],
            Lead::orderBy('id')->with('mailbox')->get()->map(fn ($l) => $l->mailbox->key)->all(),
        );
    }

    public function test_both_uses_the_only_connected_mailbox(): void
    {
        config(['mailboxes.office.password' => 'secret']);
        $this->writeTemplates();

        $this->addLead(['email' => 'a@example.com'])->assertSessionHasNoErrors();
        $this->addLead(['email' => 'b@example.com'])->assertSessionHasNoErrors();

        $this->assertSame(['office', 'office'], Lead::with('mailbox')->get()->map(fn ($l) => $l->mailbox->key)->all());
    }

    public function test_choosing_an_unconnected_mailbox_is_rejected(): void
    {
        config(['mailboxes.office.password' => 'secret']);
        $this->writeTemplates();

        $this->addLead(['send_choice' => 'gmail'])->assertSessionHasErrors(['leads' => 'Line 1: the Gmail mailbox is not connected.']);
        $this->assertSame(0, Lead::count());
    }

    public function test_both_with_nothing_connected_is_rejected(): void
    {
        $this->writeTemplates();

        $this->addLead()->assertSessionHasErrors(['leads' => 'Line 1: no mailbox is connected.']);
        $this->assertSame(0, Lead::count());
    }

    public function test_duplicate_email_is_rejected_regardless_of_case(): void
    {
        $this->connectBoth();
        $this->writeTemplates();
        $this->addLead();

        $this->addLead(['email' => ' Buyer@Example.COM '])->assertSessionHasErrors(['leads' => 'Line 1: This email is already a lead.']);
        $this->assertSame(1, Lead::count());
    }

    public function test_addresses_the_mail_library_cannot_send_to_are_rejected(): void
    {
        $this->connectBoth();
        $this->writeTemplates();

        foreach (['john@gmailcom', 'user@localhost', '"a b"@example.com'] as $bad) {
            $this->addLead(['email' => $bad])->assertSessionHasErrors('leads');
        }
        $this->assertSame(0, Lead::count());
    }

    public function test_our_own_mailbox_address_cannot_be_a_lead(): void
    {
        $this->connectBoth();
        $this->writeTemplates();

        $this->addLead(['email' => 'Operations@Seaserviceint.com'])->assertSessionHasErrors('leads');
        $this->addLead(['email' => 'seaservint@gmail.com'])->assertSessionHasErrors('leads');
        $this->assertSame(0, Lead::count());
    }

    public function test_lead_cannot_be_added_until_three_emails_are_written(): void
    {
        $this->connectBoth();
        SequenceStep::where('position', 1)->update(['subject' => 'Hi', 'body' => 'One']);
        SequenceStep::where('position', 2)->update(['body' => 'Two']);

        $this->addLead()->assertSessionHasErrors(['leads' => 'Write the three emails in Settings first.']);
        $this->assertSame(0, Lead::count());
    }

    public function test_leads_page_lists_leads_and_escapes_names(): void
    {
        $this->connectBoth();
        $this->writeTemplates();
        $this->addLead(['company' => '<script>alert(1)</script>']);

        $this->get('/leads')->assertOk()
            ->assertSee('buyer@example.com')
            ->assertSee('&lt;script&gt;', false)
            ->assertDontSee('<script>alert(1)</script>', false);
    }

    public function test_settings_saves_templates_gaps_and_limits(): void
    {
        $this->put('/settings', $this->settingsPayload())->assertRedirect('/settings')->assertSessionHasNoErrors();
        $this->assertSame(40, Mailbox::where('key', 'office')->value('daily_limit'), 'the emails tab leaves the limits alone');
        $this->put('/settings/other', $this->settingsPayload())->assertRedirect('/settings/other')->assertSessionHasNoErrors();

        $this->assertSame([0, 3, 7], SequenceStep::forSet(null)->orderBy('position')->pluck('day_offset')->all());
        $this->assertSame('Hello {{name}}', SequenceStep::where('position', 1)->value('subject'));
        $this->assertSame('Third', SequenceStep::where('position', 3)->value('body'));
        $this->assertSame(25, Mailbox::where('key', 'office')->value('daily_limit'));
        $this->assertSame(30, Mailbox::where('key', 'agency')->value('daily_limit'));
        $this->assertTrue(SequenceStep::allReady());
        $this->get('/settings')->assertOk()->assertSee('Hello {{name}}');
    }

    public function test_day_gaps_must_increase(): void
    {
        $this->put('/settings', $this->settingsPayload(['day_2' => 4, 'day_3' => 4]))->assertSessionHasErrors('day_3');
        $this->put('/settings', $this->settingsPayload(['day_2' => 0]))->assertSessionHasErrors('day_2');
        $this->put('/settings', $this->settingsPayload(['day_3' => 61]))->assertSessionHasErrors('day_3');
        $this->assertSame([0, 2, 4], SequenceStep::forSet(null)->orderBy('position')->pluck('day_offset')->all());
    }

    public function test_subject_must_be_one_line_and_limits_in_range(): void
    {
        $this->put('/settings', $this->settingsPayload(['subject_1' => "Hi\r\nBcc: x@evil.test"]))->assertSessionHasErrors('subject_1');
        $this->put('/settings/other', $this->settingsPayload(['limit_gmail' => 0]))->assertSessionHasErrors('limit_gmail');
        $this->put('/settings/other', $this->settingsPayload(['limit_office' => 2001]))->assertSessionHasErrors('limit_office');
    }

    private function settingsPayload(array $override = []): array
    {
        return $override + [
            'subject_1' => 'Hello {{name}}', 'body_1' => 'First', 'body_2' => 'Second', 'body_3' => 'Third',
            'day_2' => 3, 'day_3' => 7, 'limit_office' => 25, 'limit_gmail' => 40, 'limit_agency' => 30,
        ];
    }

    public function test_halt_cancels_scheduled_emails_only(): void
    {
        $this->connectBoth();
        $this->writeTemplates();
        $this->addLead();
        $lead = Lead::sole();
        $lead->messages()->where('step', 1)->update(['status' => MessageStatus::Sent]);

        $lead->halt(LeadStatus::Stopped);

        $this->assertSame(LeadStatus::Stopped, $lead->fresh()->status);
        $this->assertSame(
            ['sent', 'cancelled', 'cancelled'],
            $lead->messages()->orderBy('step')->pluck('status')->map(fn ($s) => $s->value)->all(),
        );
    }
}
