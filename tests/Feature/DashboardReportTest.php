<?php

namespace Tests\Feature;

use App\Enums\LeadStatus;
use App\Leads\CreateVesselCall;
use App\Models\Department;
use App\Models\Lead;
use App\Models\SequenceStep;
use App\Models\User;
use App\Replies\ReplyProcessor;
use App\Sequence\Sender;
use App\Transport\GmailTransport;
use App\Transport\IncomingMail;
use App\Transport\OfficeTransport;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Support\FakeTransport;
use Tests\TestCase;

class DashboardReportTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-12-01 10:00', 'Asia/Dhaka'));
        config(['mailboxes.office.password' => 'secret']);
        SequenceStep::where('position', 1)->update(['subject' => 'Hello', 'body' => 'One']);
        SequenceStep::where('position', 2)->update(['body' => 'Two']);
        SequenceStep::where('position', 3)->update(['body' => 'Three']);
        $this->app->instance(OfficeTransport::class, new FakeTransport);
        $this->app->instance(GmailTransport::class, new FakeTransport);
        $this->actingAs(User::factory()->create());
    }

    private function sendAll(): void
    {
        for ($i = 0; $i < 6; $i++) {
            $this->travel(4)->minutes();
            app(Sender::class)->run();
        }
    }

    private function reply(Lead $lead, bool $auto = false): void
    {
        app(ReplyProcessor::class)->process($lead->mailbox, new IncomingMail(
            remoteId: 'in-'.$lead->id.($auto ? 'a' : ''), messageId: "<r{$lead->id}".($auto ? 'a' : '').'@x.test>', threadId: null, from: $lead->email,
            subject: 'Re: Hello', body: 'Yes', referencedIds: [$lead->messages()->where('step', 1)->value('message_id')],
            receivedAt: CarbonImmutable::now(), isAutoReply: $auto,
        ));
    }

    public function test_report_counts_sent_replies_rates_departments_visits_and_upcoming_vessels(): void
    {
        $this->get('/')->assertOk()->assertSee('No emails sent yet.')->assertSee('No vessel is waiting for a reply this week.');

        $ops = Department::create(['name' => 'Operations']);
        // An earlier visit, 40 days ago: one email, no reply.
        $this->travelTo(Carbon::parse('2026-10-22 10:00', 'Asia/Dhaka'));
        app(CreateVesselCall::class)->handle(['vessel' => 'MV Star', 'eta' => '2026-10-25 08:00', 'contacts' => [['email' => 'old@star.test']]]);
        $this->sendAll();

        // Today: the same vessel again (2nd time) with two contacts, and a first-time vessel nobody answers.
        $this->travelTo(Carbon::parse('2026-12-01 10:00', 'Asia/Dhaka'));
        $star = app(CreateVesselCall::class)->handle(['vessel' => 'MV Star', 'eta' => '2026-12-04 08:00', 'contacts' => [
            ['email' => 'gen@star.test'], ['email' => 'ops@star.test', 'department_id' => $ops->id],
        ]]);
        app(CreateVesselCall::class)->handle(['vessel' => 'MV Quiet', 'eta' => '2026-12-05 08:00', 'company' => 'Quiet Line', 'contacts' => [['email' => 'a@quiet.test']]]);
        app(CreateVesselCall::class)->handle(['vessel' => 'MV Far', 'eta' => '2026-12-20 08:00', 'contacts' => [['email' => 'a@far.test']]]);
        $this->sendAll();
        $opsLead = $star->leads()->where('email', 'ops@star.test')->sole();
        $this->reply($opsLead);
        $this->reply($star->leads()->where('email', 'gen@star.test')->sole(), auto: true); // an automatic answer is not a reply
        $this->post('/emails', ['to' => 'new@else.test', 'subject' => 'Hi', 'body' => 'Custom'])->assertSessionHasNoErrors();
        Lead::where('email', 'a@far.test')->sole()->halt(LeadStatus::Bounced);

        $page = $this->get('/')->assertOk();
        // Today: 4 sequence emails, 1 custom, 1 real reply, 1 of 5 addresses replied. All time adds the old email: 1 of 6.
        $page->assertSeeInOrder(['Sequence emails sent', '>4<', '>4<', '>4<', '>5<'], false)
            ->assertSeeInOrder(['Custom emails and answers sent', '>1<', '>1<', '>1<', '>1<'], false)
            ->assertSeeInOrder(['Reply rate', '>20%<', '>20%<', '>20%<', '>17%<'], false)
            ->assertSeeInOrder(['Bounced addresses', '>1<'], false)
            ->assertSee('Office today: 4/40 sequence emails sent')
            ->assertSee('Bounce rate is high: 1 of 5 addresses bounced')
            ->assertSeeInOrder(['By department', 'General', '>5<', '>0<', '>0%<', 'Operations', '>1<', '>1<', '>100%<'], false)
            ->assertSeeInOrder(['First time', '>3<', '>0<', '>0%<', '2nd time or later', '>2<', '>1<', '>50%<'], false)
            ->assertSeeInOrder(['Vessels arriving in the next 7 days', 'MV Quiet', 'ETA 5 Dec, 08:00', 'Quiet Line', '1 contact'])
            ->assertSee('1 Dec: 5 sent, 1 replies');
        $upcoming = str($page->getContent())->after('Vessels arriving in the next 7 days');
        $this->assertFalse($upcoming->contains('MV Star'), 'a vessel that replied is not waiting');
        $this->assertFalse($upcoming->contains('MV Far'), 'an ETA beyond 7 days is not listed');
    }
}
