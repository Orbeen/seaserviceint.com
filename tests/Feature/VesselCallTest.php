<?php

namespace Tests\Feature;

use App\Enums\LeadStatus;
use App\Enums\MessageStatus;
use App\Leads\CreateVesselCall;
use App\Models\Department;
use App\Models\Lead;
use App\Models\Mailbox;
use App\Models\Message;
use App\Models\SequenceStep;
use App\Models\User;
use App\Models\VesselCall;
use App\Replies\ReplyProcessor;
use App\Sequence\Renderer;
use App\Sequence\Sender;
use App\Transport\GmailTransport;
use App\Transport\IncomingMail;
use App\Transport\OfficeTransport;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\Support\FakeTransport;
use Tests\TestCase;

class VesselCallTest extends TestCase
{
    use RefreshDatabase;

    private Department $ops;

    private Department $tech;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-12-01 10:00', 'Asia/Dhaka'));
        config(['mailboxes.office.password' => 'secret']);
        SequenceStep::where('position', 1)->update(['subject' => 'Hello', 'body' => 'General one']);
        SequenceStep::where('position', 2)->update(['body' => 'Two']);
        SequenceStep::where('position', 3)->update(['body' => 'Three']);
        $this->app->instance(OfficeTransport::class, new FakeTransport);
        $this->app->instance(GmailTransport::class, new FakeTransport);

        $this->ops = Department::create(['name' => 'Operations']);
        $this->tech = Department::create(['name' => 'Technical']);
        SequenceStep::ensureSet($this->ops->id);
        SequenceStep::forSet($this->ops->id)->where('position', 1)->update(['subject' => 'Ops', 'body' => 'Ops one']);
        SequenceStep::forSet($this->ops->id)->where('position', '>', 1)->update(['body' => 'Ops more']);
    }

    private function arrive(array $contacts, string $eta = '2026-12-07 14:00', string $vessel = 'Akij Wave'): VesselCall
    {
        return app(CreateVesselCall::class)->handle(['vessel' => $vessel, 'eta' => $eta, 'company' => 'Akij', 'contacts' => $contacts]);
    }

    private function send(int $runs = 1): void
    {
        for ($i = 0; $i < $runs; $i++) {
            app(Sender::class)->run();
            $this->travel(4)->minutes();
        }
    }

    public function test_each_address_gets_the_sequence_of_its_department(): void
    {
        $call = $this->arrive([
            ['email' => ' Info@Akij.test '],
            ['email' => 'ops@akij.test', 'department_id' => $this->ops->id, 'department_label' => 'Port Operations', 'phone' => '+880 1'],
            ['email' => 'info@akij.test', 'department_id' => $this->ops->id], // same address, another department: its own emails
            ['email' => 'tech@akij.test', 'department_id' => $this->tech->id], // no emails of its own yet: General
            ['email' => 'ops@akij.test', 'department_id' => $this->ops->id], // twice in one department: once
            ['phone' => '01700-000000', 'department_id' => $this->tech->id],
        ]);

        $leads = $call->leads()->orderBy('id')->get();
        $this->assertCount(5, $leads);
        $this->assertSame([null, $this->ops->id, $this->ops->id, null, null], $leads->pluck('sequence_department_id')->all());
        $this->assertSame('Akij Wave', $leads[1]->vessel);
        $this->assertSame('Port Operations', $leads[1]->department_label);
        $this->assertSame(LeadStatus::NoEmail, $leads[4]->status);
        $this->assertSame(0, $leads[4]->messages()->count());
        $this->assertSame(12, Message::count());

        $this->send(4);
        $this->assertSame('General one'.Renderer::FOOTER, $leads[0]->messages()->where('step', 1)->value('body'));
        $this->assertSame(MessageStatus::Scheduled, $leads[2]->messages()->where('step', 1)->value('status'), 'one email a day per address');

        $this->travelTo(Carbon::parse('2026-12-02 09:00', 'Asia/Dhaka'));
        $this->send();
        $this->assertSame('Ops one'.Renderer::FOOTER, $leads[2]->messages()->where('step', 1)->value('body'));
    }

    public function test_an_email_every_two_days_through_the_eta_day_with_emails_2_and_3_taking_turns(): void
    {
        $call = $this->arrive([['email' => 'a@akij.test']], '2026-12-09 14:00');
        $lead = $call->leads()->sole();
        $this->send();
        foreach (['03', '05', '07', '09'] as $day) {
            $this->travelTo(Carbon::parse("2026-12-{$day} 12:00", 'Asia/Dhaka'));
            $this->send();
        }

        $sent = $lead->messages()->orderBy('step')->get();
        $this->assertSame([1, 2, 3, 4, 5], $sent->pluck('step')->all());
        $this->assertSame(['General one', 'Two', 'Three', 'Two', 'Three'], $sent->map(fn ($m) => Str::before($m->body, Renderer::FOOTER))->all());
        $this->assertSame(['2026-12-01', '2026-12-03', '2026-12-05', '2026-12-07', '2026-12-09'], $sent->map(fn ($m) => $m->sent_at->toDateString())->all());
        $this->assertSame(['Re: Hello'], $sent->skip(1)->pluck('subject')->unique()->values()->all(), 'one thread, one subject');
        $this->assertSame(LeadStatus::Finished, $lead->fresh()->status, 'the next one would be after the ETA day');
        $this->actingAs(User::factory()->create())->get('/leads?phase=1')->assertOk()->assertSee('5 sent, every 2 days through the ETA day');

        $this->assertSame(1, $call->moveEta(Carbon::parse('2026-12-15 08:00', 'Asia/Dhaka')));
        $this->assertSame(LeadStatus::Active, $lead->fresh()->status);
        $this->assertSame('2026-12-11', $lead->messages()->where('step', 6)->sole()->due_at->toDateString());
    }

    public function test_same_vessel_and_eta_adds_to_the_arrival_and_a_new_eta_is_the_second_time(): void
    {
        $first = $this->arrive([['email' => 'a@akij.test']]);
        $again = $this->arrive([['email' => 'b@akij.test']], vessel: '  AKIJ   WAVE ');
        $second = $this->arrive([['email' => 'a@akij.test']], eta: '2026-12-20 08:00');

        $this->assertTrue($first->is($again));
        $this->assertSame(2, $first->leads()->count());
        $this->assertSame(1, $first->visit());
        $this->assertSame(2, $second->visit());
        $this->assertSame(1, $second->leads()->count());
    }

    public function test_bad_input_is_refused(): void
    {
        foreach ([
            [[['email' => 'a@akij.test']], '2026-11-30 23:00'], // ETA day already over
            [[['name' => 'Nobody']], '2026-12-07'],
            [[['email' => 'operations@seaserviceint.com']], '2026-12-07'],
            [[['email' => 'not-an-email']], '2026-12-07'],
        ] as [$contacts, $eta]) {
            try {
                $this->arrive($contacts, $eta);
                $this->fail('Expected a validation error.');
            } catch (ValidationException) {
            }
        }
        $this->assertSame(0, VesselCall::count());
        $this->arrive([['email' => 'a@akij.test']], '2026-12-01 01:00'); // earlier today still counts
        $this->assertSame(1, Lead::count());
    }

    public function test_emails_go_through_the_eta_day_and_never_after(): void
    {
        $call = $this->arrive([['email' => 'a@akij.test']], '2026-12-03 06:00');
        $lead = $call->leads()->sole();
        $this->send();
        $this->assertSame(MessageStatus::Sent, $lead->messages()->where('step', 1)->value('status'));

        $this->travelTo(Carbon::parse('2026-12-03 23:50', 'Asia/Dhaka')); // ETA day, after the ETA hour: still goes
        $this->send();
        $this->assertSame(MessageStatus::Sent, $lead->messages()->where('step', 2)->value('status'));

        $this->travelTo(Carbon::parse('2026-12-05 10:00', 'Asia/Dhaka'));
        $this->send();
        $this->assertSame(LeadStatus::EtaPassed, $lead->fresh()->status);
        $this->assertSame(MessageStatus::Cancelled, $lead->messages()->where('step', 3)->value('status'));
    }

    public function test_reply_stops_only_that_department_of_that_vessel(): void
    {
        $call = $this->arrive([
            ['email' => 'info@akij.test'],
            ['email' => 'ops1@akij.test', 'department_id' => $this->ops->id],
            ['email' => 'ops2@akij.test', 'department_id' => $this->ops->id],
        ]);
        $other = $this->arrive([['email' => 'ops1@akij.test', 'department_id' => $this->ops->id]], vessel: 'Mirela');
        $this->send(4);
        [$general, $ops1, $ops2] = $call->leads()->orderBy('id')->get()->all();

        app(ReplyProcessor::class)->process(Mailbox::where('key', 'office')->sole(), new IncomingMail(
            remoteId: 'in-1', messageId: '<r1@akij.test>', threadId: null, from: 'ops1@akij.test', subject: 'Re: Ops', body: 'Send a quote.',
            referencedIds: [$ops1->messages()->where('step', 1)->value('message_id')], receivedAt: CarbonImmutable::now(),
        ));

        $this->assertSame(LeadStatus::Replied, $ops1->fresh()->status);
        $this->assertSame(LeadStatus::Replied, $ops2->fresh()->status);
        $this->assertSame(LeadStatus::Active, $general->fresh()->status);
        $this->assertSame(LeadStatus::Active, $other->leads()->sole()->status);
    }

    public function test_unsubscribe_stops_the_address_for_every_vessel_and_keeps_it_out(): void
    {
        $a = $this->arrive([['email' => 'x@akij.test'], ['email' => 'y@akij.test']])->leads()->orderBy('id')->get();
        $b = $this->arrive([['email' => 'x@akij.test']], vessel: 'Mirela')->leads()->sole();

        $this->post('/unsubscribe/'.$b->unsubscribe_token)->assertOk();

        $this->assertSame(LeadStatus::Unsubscribed, $a[0]->fresh()->status);
        $this->assertSame(LeadStatus::Active, $a[1]->fresh()->status);
        $third = $this->arrive([['email' => 'x@akij.test'], ['email' => 'z@akij.test']], vessel: 'Super Tomiyasu');
        $this->assertSame(['z@akij.test'], $third->leads()->pluck('email')->all());
    }

    public function test_a_deleted_bounced_address_stops_every_vessel_and_is_not_added_again(): void
    {
        $a = $this->arrive([['email' => 'x@akij.test']])->leads()->sole();
        $b = $this->arrive([['email' => 'x@akij.test']], vessel: 'Mirela')->leads()->sole();
        $a->bounced();
        $this->assertSame(LeadStatus::Bounced, $b->fresh()->status);

        $this->actingAs(User::factory()->create());
        $this->get('/leads?status=bounced')->assertOk()->assertSee('Delete all 2 bounced');
        $this->delete('/leads/bounced')->assertRedirect();
        $this->assertSame(0, $a->newQuery()->where('email', 'x@akij.test')->count());

        $again = $this->arrive([['email' => 'x@akij.test'], ['email' => 'z@akij.test']], vessel: 'Super Tomiyasu');
        $this->assertSame(['z@akij.test'], $again->leads()->pluck('email')->all());
    }

    public function test_a_run_sends_every_forty_seconds_up_to_the_daily_limit(): void
    {
        config(['mailboxes.spacing_seconds' => 40]);
        Sleep::fake(syncWithCarbon: true);
        Mailbox::where('key', 'office')->update(['daily_limit' => 3]);
        $this->arrive(array_map(fn ($n) => ['email' => "c{$n}@akij.test"], range(1, 5)));
        $sender = app(Sender::class);

        $this->assertSame(2, $sender->run()); // at 0 s and 40 s
        $this->travelTo(Carbon::parse('2026-12-01 10:01', 'Asia/Dhaka'));
        $this->assertSame(1, $sender->run()); // waits until 80 s, then the limit of 3 is reached
        $this->travelTo(Carbon::parse('2026-12-01 10:05', 'Asia/Dhaka'));
        $this->assertSame(0, $sender->run());
    }

    public function test_a_reply_also_stops_addresses_the_eta_already_stopped_and_a_bounced_address_is_not_added_again(): void
    {
        $call = $this->arrive([['email' => 'a@akij.test', 'department_id' => $this->ops->id], ['email' => 'b@akij.test', 'department_id' => $this->ops->id], ['email' => 'gen@akij.test']], '2026-12-02 08:00');
        $this->send();
        $this->travelTo(Carbon::parse('2026-12-03 09:00', 'Asia/Dhaka'));
        app(Sender::class)->run(); // the ETA day is over: all three are ETA passed
        $a = $call->leads()->where('email', 'a@akij.test')->sole();
        $this->assertSame(LeadStatus::EtaPassed, $a->fresh()->status);

        $a->fresh()->replied();
        $this->assertSame(1, $call->moveEta(Carbon::parse('2026-12-10 08:00', 'Asia/Dhaka')), 'only General restarts');
        $this->assertSame(['a@akij.test' => 'replied', 'b@akij.test' => 'replied', 'gen@akij.test' => 'active'],
            $call->leads()->orderBy('email')->get()->mapWithKeys(fn ($l) => [$l->email => $l->status->value])->all());

        $call->leads()->where('email', 'gen@akij.test')->sole()->halt(LeadStatus::Bounced);
        $next = $this->arrive([['email' => 'gen@akij.test'], ['email' => 'new@akij.test']], '2026-12-20 08:00', 'Other Ship');
        $this->assertSame(['new@akij.test'], $next->leads()->pluck('email')->all());
    }
}
