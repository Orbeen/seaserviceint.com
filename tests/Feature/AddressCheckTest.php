<?php

namespace Tests\Feature;

use App\Enums\LeadStatus;
use App\Leads\AddressCheck;
use App\Leads\CreateLead;
use App\Models\Lead;
use App\Models\Setting;
use App\Sequence\Sender;
use App\Transport\GmailTransport;
use App\Transport\OfficeTransport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\FakeTransport;
use Tests\TestCase;

class AddressCheckTest extends TestCase
{
    use RefreshDatabase;

    /** A check whose "mail server" answers with the given lines, in order. */
    private function server(string ...$replies): AddressCheck
    {
        return new class($replies) extends AddressCheck
        {
            private $peer; // kept open: the check writes its commands to it

            public function __construct(private array $replies) {}

            protected function mailHosts(string $domain): ?array
            {
                return ['mx.'.$domain];
            }

            protected function connect(string $host, string &$error)
            {
                [$ours, $theirs] = stream_socket_pair(STREAM_PF_INET, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
                fwrite($theirs, implode("\r\n", $this->replies)."\r\n");
                stream_set_timeout($ours, 2);
                $this->peer = $theirs;

                return $ours;
            }
        };
    }

    public function test_only_a_plain_no_such_mailbox_reply_is_invalid(): void
    {
        $cases = [
            [250, '250 2.1.5 OK' , 'valid'],
            [550, '550 5.1.1 The email account that you tried to reach does not exist.', 'invalid'],
            [550, '550 5.4.1 Recipient address rejected: Access denied. AS(201806281)', 'invalid'],
            [550, '550 5.1.10 RESOLVER.ADR.RecipientNotFound; Recipient not found by SMTP address lookup', 'invalid'],
            [550, '550 No such user here', 'invalid'],
            [550, '550 User (info@example.com.tw) unknown(OTU9HLF1CODG85EN).', 'invalid'],
            [554, '554 5.7.1 Service unavailable; Client host blocked using Spamhaus', 'unknown'],
            [550, '550 5.7.1 Recipient address rejected: user unknown, but policy says no', 'unknown'],
            [450, '450 4.2.0 Greylisted, try again later', 'unknown'],
            [550, '550 Requested action not taken: mailbox unavailable', 'unknown'],
            [552, '552 5.2.2 Mailbox full', 'unknown'],
        ];
        foreach ($cases as [$code, $line, $want]) {
            $this->assertSame($want, AddressCheck::classify($code, $line), $line);
        }
    }

    public function test_the_conversation_finds_missing_mailboxes_and_catch_all_servers(): void
    {
        $greeting = ['220 mx.example.com ESMTP', '250-mx.example.com', '250 SIZE 35882577', '250 2.1.0 OK'];

        $this->assertSame('invalid', $this->server(...[...$greeting, '550-5.1.1 The email account that you', '550 5.1.1 tried to reach does not exist.'])->check('gone@example.com')[0]);
        $this->assertSame('valid', $this->server(...[...$greeting, '250 2.1.5 OK', '550 5.1.1 no such user'])->check('ops@example.com')[0]);
        [$result, $reply] = $this->server(...[...$greeting, '250 2.1.5 OK', '250 2.1.5 OK'])->check('anyone@example.com');
        $this->assertSame(['unknown', true], [$result, str_contains($reply, 'catch-all')]);
        $this->assertSame('unknown', $this->server('421 Too busy')->check('ops@example.com')[0]);
        $this->assertSame('invalid', $this->server()->check('not an address')[0]);
    }

    public function test_the_finder_asks_names_only_where_a_made_up_address_is_refused(): void
    {
        $greeting = ['220 mx', '250 mx', '250 OK'];
        $names = ['info', 'ops', 'crewing', 'hr'];

        $this->assertSame(['ok', ['ops@example.com'], '550 5.1.1 no such user'],
            $this->server(...[...$greeting, '550 5.1.1 no such user', '550 5.1.1 no such user', '250 OK', '550 5.1.1 no such user', '550 5.1.1 no such user'])->find('example.com', $names));
        $this->assertSame('catch_all', $this->server(...[...$greeting, '250 OK'])->find('example.com', $names)[0]);
        $this->assertSame('unknown', $this->server(...[...$greeting, '554 5.7.1 blocked'])->find('example.com', $names)[0]);
        $this->assertSame(['ok', ['info@example.com']], array_slice($this->server(...[...$greeting, '550 5.1.1 no', '250 OK', '421 too many'])->find('example.com', $names), 0, 2), 'stops when the server tires');
    }

    public function test_results_are_only_shown_until_stopping_is_turned_on(): void
    {
        \App\Models\SequenceStep::query()->update(['subject' => 'Hello', 'body' => 'Text']);
        $this->app->instance(OfficeTransport::class, new FakeTransport);
        $this->app->instance(GmailTransport::class, new FakeTransport);
        config(['mailboxes.office.password' => 'secret']);
        $lead = app(CreateLead::class)->handle(['email' => 'gone@example.com', 'send_choice' => 'office']);
        $other = app(CreateLead::class)->handle(['email' => 'new@example.com', 'send_choice' => 'office']);
        $mailbox = $lead->mailbox;

        (new AddressCheck)->record('gone@example.com', 'invalid', '550 5.1.1 does not exist');
        $this->assertSame([LeadStatus::Active, 'invalid'], [$lead->fresh()->status, $lead->fresh()->email_check], 'off: only shown');

        Setting::updateOrCreate(['key' => 'address_check_stops'], ['value' => '1']);
        $this->assertSame($lead->id, app(Sender::class)->nextDue($mailbox)?->lead_id, 'a checked lead may go');
        (new AddressCheck)->record('gone@example.com', 'invalid', '550 5.1.1 does not exist');
        $this->assertSame(LeadStatus::Bounced, $lead->fresh()->status, 'on: stopped');
        $this->assertNull(app(Sender::class)->nextDue($mailbox), 'a new unchecked lead waits for its check');

        $this->travel(31)->minutes();
        $this->assertSame($other->id, app(Sender::class)->nextDue($mailbox)?->lead_id, 'but never longer than 30 minutes');
    }
}
