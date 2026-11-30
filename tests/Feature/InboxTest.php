<?php

namespace Tests\Feature;

use App\Models\Mailbox;
use App\Models\User;
use App\Transport\GmailAuth;
use App\Transport\GmailTransport;
use App\Transport\OfficeTransport;
use Carbon\CarbonImmutable;
use DirectoryTree\ImapEngine\Testing\FakeFolder;
use DirectoryTree\ImapEngine\Testing\FakeMailbox;
use DirectoryTree\ImapEngine\Testing\FakeMessage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\Support\FakeTransport;
use Tests\TestCase;

class InboxTest extends TestCase
{
    use RefreshDatabase;

    private const API = 'https://gmail.googleapis.com/gmail/v1/users/me';

    private FakeTransport $office;

    protected function setUp(): void
    {
        parent::setUp();
        config(['mailboxes.office.password' => 'secret']);
        $this->office = new FakeTransport;
        $this->office->inboxPage = ['mails' => [
            ['id' => '12', 'from' => 'Rahim <rahim@ocean.test>', 'subject' => 'Need PDA for MV Star', 'date' => CarbonImmutable::parse('2026-12-01 09:00')],
        ], 'next' => '2'];
        $this->office->inboxMessages['12'] = ['from' => 'Rahim <rahim@ocean.test>', 'to' => 'office@seaservint.com', 'subject' => 'Need PDA for MV Star', 'date' => CarbonImmutable::parse('2026-12-01 09:00'), 'body' => "Hello,\nPlease send the PDA."];
        $this->app->instance(OfficeTransport::class, $this->office);
        $this->app->instance(GmailTransport::class, new FakeTransport);
        $this->actingAs(User::factory()->create());
    }

    public function test_inbox_lists_a_mailboxs_newest_mail(): void
    {
        $this->get('/inbox')->assertRedirect('/inbox/office'); // the first connected mailbox

        $this->get('/inbox/office')->assertOk()
            ->assertSee('Need PDA for MV Star')->assertSee('Rahim &lt;rahim@ocean.test&gt;', false)
            ->assertSee(route('inbox.show', ['mailbox' => 'office', 'id' => '12']), false)
            ->assertSee(route('inbox.index', ['mailbox' => 'office', 'page' => '2']), false);
    }

    public function test_one_email_can_be_read(): void
    {
        $this->get(route('inbox.show', ['mailbox' => 'office', 'id' => '12']))->assertOk()
            ->assertSee('Need PDA for MV Star')->assertSee('Please send the PDA.');
        $this->get(route('inbox.show', ['mailbox' => 'office', 'id' => '99']))->assertNotFound();
    }

    public function test_bad_input_and_problems_are_handled(): void
    {
        $this->get('/inbox/fax')->assertNotFound();
        $this->get('/inbox/agency')->assertOk()->assertSee('Agency is not connected.');
        $this->get('/inbox/office/read/..%2F1')->assertNotFound();

        $this->office->inboxError = new RuntimeException('IMAP: connection refused');
        $this->get('/inbox/office')->assertOk()->assertSee('Could not read the inbox: IMAP: connection refused');
    }

    public function test_guest_cannot_read_the_inbox(): void
    {
        auth()->logout();
        $this->get('/inbox/office')->assertRedirect('/login');
    }

    public function test_office_inbox_reads_newest_first_and_leaves_mail_unread(): void
    {
        $raw = fn (string $subject, string $body) => "From: Rahim <rahim@ocean.test>\r\nTo: office@seaservint.com\r\nSubject: {$subject}\r\nDate: Tue, 01 Dec 2026 10:00:00 +0600\r\nContent-Type: text/plain; charset=utf-8\r\n\r\n{$body}\r\n";
        $inbox = new FakeFolder('INBOX', messages: [new FakeMessage(5, contents: $raw('Older', 'one')), new FakeMessage(9, contents: $raw('Newer', 'two'))]);
        $t = new OfficeTransport(fn () => null, fn () => new FakeMailbox(folders: [$inbox]));
        $mailbox = Mailbox::where('key', 'office')->sole();

        $page = $t->inbox($mailbox, null);
        $this->assertSame(['9', '5'], array_column($page['mails'], 'id'));
        $this->assertSame('Newer', $page['mails'][0]['subject']);
        $this->assertSame('Rahim <rahim@ocean.test>', $page['mails'][0]['from']);
        $this->assertNull($page['next']);

        $this->assertSame('two', trim($t->inboxMessage($mailbox, '9')['body']));
        $this->assertNull($t->inboxMessage($mailbox, '77'));
    }

    public function test_gmail_inbox_lists_the_inbox_label_with_pages(): void
    {
        $mailbox = Mailbox::where('key', 'gmail')->sole();
        $mailbox->update(['secret' => 'refresh-abc']);
        config(['mailboxes.gmail.client_id' => 'id.apps.googleusercontent.com', 'mailboxes.gmail.client_secret' => 's']);
        Http::fake([
            'https://oauth2.googleapis.com/token' => Http::response(['access_token' => 'tok', 'expires_in' => 3600]),
            self::API.'/messages?*' => Http::response(['messages' => [['id' => 'g1']], 'nextPageToken' => 'NEXT']),
            self::API.'/messages/g1?*' => Http::response(['id' => 'g1', 'internalDate' => '1764561000000', 'snippet' => 'Hi', 'payload' => [
                'mimeType' => 'text/plain',
                'headers' => [['name' => 'From', 'value' => 'Lee <lee@x.test>'], ['name' => 'To', 'value' => 'seaservint@gmail.com'], ['name' => 'Subject', 'value' => 'Crew change']],
                'body' => ['data' => rtrim(strtr(base64_encode('Need crew change'), '+/', '-_'), '=')],
            ]]),
        ]);
        $t = new GmailTransport(app(GmailAuth::class)); // the real one; setUp swapped in a fake for the pages

        $page = $t->inbox($mailbox, 'PREV');
        $this->assertSame([['id' => 'g1', 'from' => 'Lee <lee@x.test>', 'subject' => 'Crew change']], array_map(fn ($m) => array_diff_key($m, ['date' => 1]), $page['mails']));
        $this->assertSame('NEXT', $page['next']);
        Http::assertSent(fn (Request $r) => str_starts_with($r->url(), self::API.'/messages?') && $r['labelIds'] === 'INBOX' && $r['pageToken'] === 'PREV');

        $mail = $t->inboxMessage($mailbox, 'g1');
        $this->assertSame(['Lee <lee@x.test>', 'seaservint@gmail.com', 'Crew change', 'Need crew change'], [$mail['from'], $mail['to'], $mail['subject'], $mail['body']]);
    }
}
