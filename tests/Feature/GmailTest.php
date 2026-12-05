<?php

namespace Tests\Feature;

use App\Models\Mailbox;
use App\Models\Message;
use App\Models\User;
use App\Transport\GmailTransport;
use App\Transport\MailNotSent;
use App\Transport\MailOutcomeUnknown;
use App\Transport\OutgoingMail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

class GmailTest extends TestCase
{
    use RefreshDatabase;

    private const API = 'https://gmail.googleapis.com/gmail/v1/users/me';

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-12-01 10:00', 'Asia/Dhaka'));
        config(['mailboxes.gmail.client_id' => 'client-123', 'mailboxes.gmail.client_secret' => 'shh']);
    }

    private function gmail(): Mailbox
    {
        return Mailbox::where('key', 'gmail')->sole();
    }

    private function connected(): Mailbox
    {
        $this->gmail()->update(['secret' => 'refresh-abc']);

        return $this->gmail();
    }

    private static function b64(string $s): string
    {
        return rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
    }

    private function outgoing(?string $threadId = null): OutgoingMail
    {
        return new OutgoingMail('buyer@example.com', 'Hello', 'Body', '<ours-1@seaservint.com>', threadId: $threadId, unsubscribeUrl: 'https://email.seaservint.com/unsubscribe/t');
    }

    private function tokenOk(): array
    {
        return ['https://oauth2.googleapis.com/token' => Http::response(['access_token' => 'access-1', 'expires_in' => 3599])];
    }

    public function test_unreadable_token_counts_as_not_connected(): void
    {
        DB::table('mailboxes')->where('key', 'gmail')->update(['secret' => 'not-encrypted-or-old-app-key']);

        $this->assertNull($this->gmail()->secret);
        $this->assertFalse($this->gmail()->isConnected());
        $this->actingAs(User::factory()->create())->get('/')->assertOk()->assertSee('Gmail is not connected');
    }

    public function test_connect_asks_for_offline_send_and_read(): void
    {
        $this->actingAs(User::factory()->create());

        $response = $this->get('/gmail/connect');

        $location = $response->assertRedirect()->headers->get('Location');
        $this->assertStringStartsWith('https://accounts.google.com/o/oauth2/v2/auth?', $location);
        parse_str(parse_url($location, PHP_URL_QUERY), $q);
        $this->assertSame('client-123', $q['client_id']);
        $this->assertSame(route('gmail.callback'), $q['redirect_uri']);
        $this->assertSame('https://www.googleapis.com/auth/gmail.send https://www.googleapis.com/auth/gmail.readonly', $q['scope']);
        $this->assertSame('offline', $q['access_type']);
        $this->assertSame('consent', $q['prompt']);
        $this->assertSame('code', $q['response_type']);
        $this->assertSame('seaservint@gmail.com', $q['login_hint']);
        $this->assertSame(40, strlen($q['state']));
        $this->assertSame($q['state'], session('gmail_oauth_state'));
    }

    public function test_connect_without_google_keys_explains(): void
    {
        config(['mailboxes.gmail.client_id' => null]);
        $this->actingAs(User::factory()->create());

        $this->get('/gmail/connect')->assertRedirect('/settings/other')->assertSessionHas('error');
    }

    public function test_callback_with_wrong_state_is_rejected(): void
    {
        Http::fake();
        $this->actingAs(User::factory()->create())->withSession(['gmail_oauth_state' => 'right-state']);

        $this->get('/gmail/callback?state=wrong-state&code=abc')->assertRedirect('/settings/other')->assertSessionHas('error');

        Http::assertNothingSent();
        $this->assertNull($this->gmail()->secret);
    }

    public function test_callback_stores_refresh_token_encrypted_for_the_right_account(): void
    {
        Http::fake([
            'https://oauth2.googleapis.com/token' => Http::response(['access_token' => 'access-1', 'refresh_token' => 'refresh-xyz']),
            self::API.'/profile' => Http::response(['emailAddress' => 'SeaServInt@gmail.com']),
        ]);
        $this->actingAs(User::factory()->create())->withSession(['gmail_oauth_state' => 'right-state']);

        $this->get('/gmail/callback?state=right-state&code=the-code')->assertRedirect('/settings/other')->assertSessionHas('status');

        $this->assertSame('refresh-xyz', $this->gmail()->secret);
        $this->assertNotSame('refresh-xyz', DB::table('mailboxes')->where('key', 'gmail')->value('secret'));
        $this->assertTrue($this->gmail()->isConnected());
        Http::assertSent(fn (Request $r) => $r->url() === 'https://oauth2.googleapis.com/token'
            && $r['grant_type'] === 'authorization_code' && $r['code'] === 'the-code' && $r['redirect_uri'] === route('gmail.callback'));
    }

    public function test_wrong_google_account_is_refused(): void
    {
        Http::fake([
            'https://oauth2.googleapis.com/token' => Http::response(['access_token' => 'access-1', 'refresh_token' => 'refresh-xyz']),
            self::API.'/profile' => Http::response(['emailAddress' => 'someone.else@gmail.com']),
            'https://oauth2.googleapis.com/revoke*' => Http::response([]),
        ]);
        $this->actingAs(User::factory()->create())->withSession(['gmail_oauth_state' => 's']);

        $this->get('/gmail/callback?state=s&code=c')->assertRedirect('/settings/other')
            ->assertSessionHas('error', fn ($e) => str_contains($e, 'someone.else@gmail.com') && str_contains($e, 'seaservint@gmail.com'));

        $this->assertNull($this->gmail()->secret);
    }

    public function test_callback_without_refresh_token_is_refused(): void
    {
        Http::fake([
            'https://oauth2.googleapis.com/token' => Http::response(['access_token' => 'access-1']),
            self::API.'/profile' => Http::response(['emailAddress' => 'seaservint@gmail.com']),
        ]);
        $this->actingAs(User::factory()->create())->withSession(['gmail_oauth_state' => 's']);

        $this->get('/gmail/callback?state=s&code=c')->assertSessionHas('error');
        $this->assertNull($this->gmail()->secret);
    }

    public function test_denied_consent_is_explained(): void
    {
        Http::fake();
        $this->actingAs(User::factory()->create())->withSession(['gmail_oauth_state' => 's']);

        $this->get('/gmail/callback?state=s&error=access_denied')->assertRedirect('/settings/other')->assertSessionHas('error');
        Http::assertNothingSent();
    }

    public function test_revoked_token_disconnects_mailbox(): void
    {
        Http::fake(['https://oauth2.googleapis.com/token' => Http::response(['error' => 'invalid_grant', 'error_description' => 'Token has been expired or revoked.'], 400)]);
        $mailbox = $this->connected();

        try {
            app(GmailTransport::class)->send($mailbox, $this->outgoing());
            $this->fail('expected MailNotSent');
        } catch (MailNotSent $e) {
            $this->assertStringContainsString('Connect Gmail again', $e->getMessage());
        }

        $this->assertNull($this->gmail()->secret);
        $this->assertStringContainsString('Connect Gmail again', $this->gmail()->last_error);
        $this->assertFalse($this->gmail()->isConnected());
    }

    public function test_access_token_is_reused(): void
    {
        Http::fake($this->tokenOk() + [self::API.'/profile' => Http::response(['emailAddress' => 'seaservint@gmail.com'])]);
        $t = app(GmailTransport::class);

        $t->test($this->connected());
        $t->test($this->gmail());

        Http::assertSentCount(3);
    }

    public function test_send_reads_back_the_real_message_id(): void
    {
        Http::fake($this->tokenOk() + [
            self::API.'/messages/send' => Http::response(['id' => 'm1', 'threadId' => 't1']),
            self::API.'/messages/m1*' => Http::response(['payload' => ['headers' => [['name' => 'Message-Id', 'value' => '<CA123@mail.gmail.com>']]]]),
        ]);

        $sent = app(GmailTransport::class)->send($this->connected(), $this->outgoing('t0'));

        $this->assertSame('<CA123@mail.gmail.com>', $sent->messageId);
        $this->assertSame('m1', $sent->remoteId);
        $this->assertSame('t1', $sent->threadId);
        Http::assertSent(function (Request $r) {
            if ($r->url() !== self::API.'/messages/send') {
                return false;
            }
            $raw = base64_decode(strtr($r['raw'], '-_', '+/'));

            return $r['threadId'] === 't0' && str_contains($raw, 'Message-ID: <ours-1@seaservint.com>')
                && str_contains($raw, 'From: seaservint@gmail.com') && $r->hasHeader('Authorization', 'Bearer access-1');
        });
    }

    public function test_failed_read_back_still_counts_as_sent(): void
    {
        Http::fake($this->tokenOk() + [
            self::API.'/messages/send' => Http::response(['id' => 'm1', 'threadId' => 't1']),
            self::API.'/messages/m1*' => Http::response([], 500),
        ]);

        $this->assertSame('<ours-1@seaservint.com>', app(GmailTransport::class)->send($this->connected(), $this->outgoing())->messageId);
    }

    public function test_4xx_is_not_sent_and_5xx_or_timeout_is_unknown(): void
    {
        $cases = [
            [Http::response(['error' => ['message' => 'Invalid To header']], 400), \App\Transport\MailRejected::class],
            [Http::response(['error' => ['message' => 'Precondition check failed.']], 400), MailNotSent::class],
            [Http::response(['error' => ['message' => 'Rate limit exceeded']], 429), MailNotSent::class],
            [Http::response(['error' => ['message' => 'Backend Error']], 500), MailOutcomeUnknown::class],
            [fn () => throw new ConnectionException('cURL error 28: timed out'), MailOutcomeUnknown::class],
        ];

        $current = null;
        Http::fake($this->tokenOk() + [self::API.'/messages/send' => function () use (&$current) {
            return is_callable($current) ? $current() : $current;
        }]);

        foreach ($cases as [$answer, $expected]) {
            $current = $answer;
            try {
                app(GmailTransport::class)->send($this->connected(), $this->outgoing());
                $this->fail("expected {$expected}");
            } catch (MailNotSent|MailOutcomeUnknown $e) {
                $this->assertInstanceOf($expected, $e, $e->getMessage());
            }
        }
    }

    public function test_fetch_includes_spam_and_decodes_plain_text(): void
    {
        $mailbox = $this->connected();
        $mailbox->update(['sync_cursor' => (string) now()->subMinutes(5)->timestamp]);

        Http::fake($this->tokenOk() + [
            self::API.'/messages?*' => function (Request $r) {
                return isset($r['pageToken'])
                    ? Http::response(['messages' => [['id' => 'b3', 'threadId' => 'tb']]])
                    : Http::response(['messages' => [['id' => 'p1', 'threadId' => 't1'], ['id' => 'h2', 'threadId' => 't2']], 'nextPageToken' => 'page2']);
            },
            self::API.'/messages/p1*' => Http::response(['id' => 'p1', 'threadId' => 't1', 'internalDate' => '1764561000000', 'payload' => [
                'mimeType' => 'multipart/alternative',
                'headers' => [
                    ['name' => 'From', 'value' => 'Rahim <Buyer@Example.com>'], ['name' => 'Subject', 'value' => 'Re: Hello'],
                    ['name' => 'Message-ID', 'value' => '<r1@example.com>'], ['name' => 'In-Reply-To', 'value' => '<ours-1@seaservint.com>'],
                    ['name' => 'References', 'value' => '<ours-0@seaservint.com> <ours-1@seaservint.com>'],
                ],
                'parts' => [
                    ['mimeType' => 'text/plain', 'body' => ['data' => self::b64("Yes — let's talk.")]],
                    ['mimeType' => 'text/html', 'body' => ['data' => self::b64('<p>Yes</p>')]],
                ],
            ]]),
            self::API.'/messages/h2*' => Http::response(['id' => 'h2', 'threadId' => 't2', 'internalDate' => '1764561000000', 'payload' => [
                'mimeType' => 'text/html',
                'headers' => [['name' => 'From', 'value' => 'x@example.com'], ['name' => 'Subject', 'value' => 'Hi'], ['name' => 'Auto-Submitted', 'value' => 'auto-replied']],
                'body' => ['data' => self::b64('<p>Away<br>until Monday</p>')],
            ]]),
            self::API.'/messages/b3*' => Http::response(['id' => 'b3', 'threadId' => 'tb', 'internalDate' => '1764561000000', 'payload' => [
                'mimeType' => 'multipart/report',
                'headers' => [['name' => 'From', 'value' => 'Mail Delivery Subsystem <mailer-daemon@googlemail.com>'], ['name' => 'Subject', 'value' => 'Delivery Status Notification (Failure)'], ['name' => 'X-Failed-Recipients', 'value' => 'gone@example.com']],
                'parts' => [
                    ['mimeType' => 'text/plain', 'body' => ['data' => self::b64('Address not found')]],
                    ['mimeType' => 'message/delivery-status', 'body' => ['data' => self::b64("Final-Recipient: rfc822; gone@example.com\nStatus: 5.1.1")]],
                ],
            ]]),
        ]);

        $result = app(GmailTransport::class)->fetch($mailbox);

        Http::assertSent(function (Request $r) {
            if (! str_starts_with($r->url(), self::API.'/messages?')) {
                return false;
            }
            $after = now()->subMinutes(5)->timestamp - 3600;

            return $r['includeSpamTrash'] === 'true' && $r['q'] === "after:{$after} -in:sent -in:drafts -in:chats";
        });
        $this->assertCount(3, $result->mails);
        [$plain, $html, $bounce] = $result->mails;
        $this->assertSame('p1', $plain->remoteId);
        $this->assertSame('t1', $plain->threadId);
        $this->assertSame('buyer@example.com', $plain->from);
        $this->assertSame("Yes — let's talk.", $plain->body);
        $this->assertSame('<r1@example.com>', $plain->messageId);
        $this->assertSame(['<ours-1@seaservint.com>', '<ours-0@seaservint.com>'], $plain->referencedIds);
        $this->assertSame("Away\nuntil Monday", $html->body);
        $this->assertTrue($html->isAutoReply);
        $this->assertTrue($bounce->isBounce);
        $this->assertSame('gone@example.com', $bounce->bouncedAddress);
        $this->assertSame(['after' => now()->timestamp, 'seen' => ['p1', 'h2', 'b3']], json_decode($result->cursor, true));
    }

    public function test_fetch_skips_mail_already_stored(): void
    {
        $mailbox = $this->connected();
        $lead = \App\Models\Lead::create(['email' => 'a@example.com', 'send_choice' => 'gmail', 'mailbox_id' => $mailbox->id, 'status' => 'replied', 'unsubscribe_token' => str_repeat('a', 64)]);
        $lead->messages()->create(['mailbox_id' => $mailbox->id, 'direction' => 'in', 'status' => 'received', 'remote_id' => 'p1']);
        Http::fake($this->tokenOk() + [self::API.'/messages?*' => Http::response(['messages' => [['id' => 'p1', 'threadId' => 't1']]])]);

        $this->assertSame([], app(GmailTransport::class)->fetch($mailbox)->mails);
        Http::assertNotSent(fn (Request $r) => str_starts_with($r->url(), self::API.'/messages/p1'));
    }

    public function test_fetch_does_not_download_mail_it_checked_last_time(): void
    {
        $mailbox = $this->connected();
        $mailbox->update(['sync_cursor' => json_encode(['after' => now()->subMinutes(5)->timestamp, 'seen' => ['old1']])]);
        Http::fake($this->tokenOk() + [
            self::API.'/messages?*' => Http::response(['messages' => [['id' => 'old1', 'threadId' => 't1'], ['id' => 'new2', 'threadId' => 't2']]]),
            self::API.'/messages/new2*' => Http::response(['id' => 'new2', 'threadId' => 't2', 'payload' => [
                'mimeType' => 'text/plain', 'headers' => [['name' => 'From', 'value' => 'x@example.com']], 'body' => ['data' => self::b64('Hi')],
            ]]),
        ]);

        $result = app(GmailTransport::class)->fetch($mailbox);

        $this->assertSame(['new2'], array_map(fn ($m) => $m->remoteId, $result->mails));
        Http::assertNotSent(fn (Request $r) => str_starts_with($r->url(), self::API.'/messages/old1'));
        Http::assertSent(fn (Request $r) => str_starts_with($r->url(), self::API.'/messages?')
            && $r['q'] === 'after:'.(now()->subMinutes(5)->timestamp - 3600).' -in:sent -in:drafts -in:chats');
        $this->assertSame(['old1', 'new2'], json_decode($result->cursor, true)['seen']);
    }

    public function test_fetch_error_is_reported(): void
    {
        Http::fake($this->tokenOk() + [self::API.'/messages?*' => Http::response(['error' => ['message' => 'Backend Error']], 503)]);

        $this->expectException(RuntimeException::class);
        app(GmailTransport::class)->fetch($this->connected());
    }
}
