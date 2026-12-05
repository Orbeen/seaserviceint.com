<?php

namespace Tests\Feature;

use App\Models\Mailbox;
use App\Transport\IncomingClassifier;
use App\Transport\MailNotSent;
use App\Transport\MailOutcomeUnknown;
use App\Transport\MailRejected;
use App\Transport\MimeFactory;
use App\Transport\OfficeTransport;
use App\Transport\OutgoingMail;
use DirectoryTree\ImapEngine\Testing\FakeFolder;
use DirectoryTree\ImapEngine\Testing\FakeMailbox;
use DirectoryTree\ImapEngine\Testing\FakeMessage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Exception\UnexpectedResponseException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mime\RawMessage;
use Tests\TestCase;
use Throwable;

class OfficeTransportTest extends TestCase
{
    use RefreshDatabase;

    private function outgoing(array $over = []): OutgoingMail
    {
        return new OutgoingMail(...$over + [
            'to' => 'buyer@example.com',
            'subject' => 'Re: Hello',
            'body' => "Hi,\nsecond.",
            'messageId' => '<abc-2@seaservint.com>',
            'inReplyTo' => '<abc-1@seaservint.com>',
            'references' => ['<abc-1@seaservint.com>'],
            'unsubscribeUrl' => 'https://email.seaservint.com/unsubscribe/tok',
        ]);
    }

    public function test_mime_has_message_id_threading_and_unsubscribe_headers(): void
    {
        $raw = MimeFactory::make('office@seaservint.com', $this->outgoing())->toString();

        $this->assertStringContainsString("Message-ID: <abc-2@seaservint.com>\r\n", $raw);
        $this->assertStringContainsString("In-Reply-To: <abc-1@seaservint.com>\r\n", $raw);
        $this->assertStringContainsString("References: <abc-1@seaservint.com>\r\n", $raw);
        $this->assertStringContainsString("List-Unsubscribe: <https://email.seaservint.com/unsubscribe/tok>\r\n", $raw);
        $this->assertStringContainsString("List-Unsubscribe-Post: List-Unsubscribe=One-Click\r\n", $raw);
        $this->assertStringContainsString("From: office@seaservint.com\r\n", $raw);
        $this->assertStringContainsString('Content-Type: text/plain; charset=utf-8', $raw);
    }

    public function test_first_email_has_no_threading_headers(): void
    {
        $raw = MimeFactory::make('office@seaservint.com', $this->outgoing(['inReplyTo' => null, 'references' => []]))->toString();

        $this->assertStringNotContainsString('In-Reply-To:', $raw);
        $this->assertStringNotContainsString('References:', $raw);
    }

    public function test_header_values_with_line_breaks_are_refused(): void
    {
        foreach ([['subject' => "Hi\r\nBcc: x@evil.test"], ['to' => "a@example.com\nBcc: x@evil.test"], ['unsubscribeUrl' => "https://x\r\nBcc: y"]] as $bad) {
            try {
                MimeFactory::make('office@seaservint.com', $this->outgoing($bad));
                $this->fail('expected a refusal for '.json_encode($bad));
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_classifier_detects_auto_replies(): void
    {
        $c = new IncomingClassifier;
        $plain = ['isAutoReply' => false, 'isBounce' => false, 'bouncedAddress' => null];

        $this->assertSame($plain, $c->classify('buyer@example.com', 'Re: Hello', [], 'Thanks!'));
        $this->assertTrue($c->classify('buyer@example.com', 'Re: Hello', ['auto-submitted' => 'auto-replied'], '')['isAutoReply']);
        $this->assertFalse($c->classify('buyer@example.com', 'Re: Hello', ['auto-submitted' => 'no'], '')['isAutoReply']);
        $this->assertTrue($c->classify('buyer@example.com', 'Re: Hello', ['x-autoreply' => 'yes'], '')['isAutoReply']);
        $this->assertTrue($c->classify('buyer@example.com', 'Re: Hello', ['precedence' => 'auto_reply'], '')['isAutoReply']);
        $this->assertTrue($c->classify('buyer@example.com', 'Automatic reply: Hello', [], '')['isAutoReply']);
        $this->assertTrue($c->classify('buyer@example.com', 'Out of Office: Hello', [], '')['isAutoReply']);
    }

    public function test_read_and_delivery_receipts_are_not_replies(): void
    {
        $c = new IncomingClassifier;
        $auto = fn (string $subject, array $headers = [], string $body = '') => $c->classify('ops@bluefleet.test', $subject, $headers, $body)['isAutoReply'];

        $this->assertTrue($auto('Read: MV SUPER TOMIYASU, OPA -OWS Husbandry appointment'));
        $this->assertTrue($auto('Not read: MV Star'));
        $this->assertTrue($auto('Delivered: MV Star'));
        $this->assertTrue($auto('Lu : MV Star'));
        $this->assertTrue($auto('Gelesen: MV Star'));
        $this->assertTrue($auto('MV Star', ['content-type' => 'multipart/report; report-type=disposition-notification; boundary="x"']));
        $this->assertTrue($auto('MV Star', [], "Your message\n\n  To: Operations\n  Subject: MV Star\n\nwas read on Monday, 1 December 2026 10:02:11 (UTC+02:00)"));
        // A person writing about reading something is still a reply.
        $this->assertFalse($auto('Re: MV Star', [], 'I have read your offer, please send the PDA.'));
        $this->assertFalse($auto('Re: Read: MV Star', [], 'Yes, interested.'));
    }

    public function test_classifier_detects_permanent_bounces(): void
    {
        $dsn = "This is the mail system.\r\n\r\nFinal-Recipient: rfc822; Buyer@Example.com\r\nAction: failed\r\nStatus: 5.1.1\r\n";
        $result = (new IncomingClassifier)->classify('MAILER-DAEMON@seaservint.com', 'Undelivered Mail Returned to Sender', [], $dsn);

        $this->assertSame(['isAutoReply' => false, 'isBounce' => true, 'bouncedAddress' => 'buyer@example.com'], $result);
    }

    public function test_classifier_reads_x_failed_recipients(): void
    {
        $result = (new IncomingClassifier)->classify('mailer-daemon@googlemail.com', 'Delivery Status Notification (Failure)', ['x-failed-recipients' => 'gone@example.com'], 'Address not found');

        $this->assertTrue($result['isBounce']);
        $this->assertSame('gone@example.com', $result['bouncedAddress']);
    }

    public function test_classifier_treats_delay_as_automatic_not_bounce(): void
    {
        $dsn = "Final-Recipient: rfc822; buyer@example.com\r\nAction: delayed\r\nStatus: 4.4.7\r\n";
        $result = (new IncomingClassifier)->classify('postmaster@seaservint.com', 'Delivery delayed', ['content-type' => 'multipart/report; report-type=delivery-status'], $dsn);

        $this->assertTrue($result['isAutoReply']);
        $this->assertFalse($result['isBounce']);
    }

    public function test_bounce_markers_from_an_ordinary_sender_are_a_normal_reply(): void
    {
        $c = new IncomingClassifier;
        $tricky = "Content-Type: multipart/report; report-type=delivery-status\r\nFinal-Recipient: rfc822; buyer@example.com\r\nStatus: 5.1.1";

        $this->assertFalse($c->classify('buyer@example.com', 'Re: Hello', [], $tricky)['isBounce']);
        $this->assertFalse($c->classify('buyer@example.com', 'Re: Hello', ['x-failed-recipients' => 'buyer@example.com'], 'hi')['isBounce']);
        $this->assertFalse($c->classify('buyer@example.com', 'Undelivered Mail Returned to Sender', [], 'joke')['isBounce']);
    }

    public function test_classifier_ignores_status_lines_in_ordinary_replies(): void
    {
        $result = (new IncomingClassifier)->classify('buyer@example.com', 'Re: Hello', [], "Our order Status: 5.0.0 is fine\r\nFinal-Recipient: rfc822; x@y.z");

        $this->assertFalse($result['isBounce']);
        $this->assertFalse($result['isAutoReply']);
    }

    private function office(?Throwable $startError = null, ?Throwable $sendError = null, ?FakeMailbox $imap = null): OfficeTransport
    {
        config(['mailboxes.office.password' => 'pw-secret-123']);
        $smtp = new class($startError, $sendError) extends EsmtpTransport
        {
            public array $sent = [];

            public function __construct(private ?Throwable $startError, private ?Throwable $sendError)
            {
                parent::__construct('localhost', 465, true);
            }

            public function start(): void
            {
                if ($this->startError) {
                    throw $this->startError;
                }
            }

            public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
            {
                if ($this->sendError) {
                    throw $this->sendError;
                }
                $this->sent[] = $message;

                return new SentMessage($message, $envelope ?? Envelope::create($message));
            }

            public function stop(): void {}
        };

        return new OfficeTransport(fn () => $smtp, fn () => $imap ?? new FakeMailbox(folders: [new FakeFolder('INBOX'), new FakeFolder('INBOX.Sent')]));
    }

    private function sendWith(OfficeTransport $t): void
    {
        $t->send(Mailbox::where('key', 'office')->sole(), $this->outgoing());
    }

    public function test_smtp_success_returns_our_message_id_and_keeps_a_copy_in_sent(): void
    {
        $sentFolder = new FakeFolder('INBOX.Sent');
        $t = $this->office(imap: new FakeMailbox(folders: [new FakeFolder('INBOX'), $sentFolder]));

        $result = $t->send(Mailbox::where('key', 'office')->sole(), $this->outgoing());

        $this->assertSame('<abc-2@seaservint.com>', $result->messageId);
        $this->assertNull($result->threadId);
        $this->assertCount(1, $sentFolder->getMessages());
        $this->assertStringContainsString('Message-ID: <abc-2@seaservint.com>', (string) $sentFolder->getMessages()[0]);
    }

    public function test_empty_sent_folder_setting_keeps_no_copy(): void
    {
        config(['mailboxes.office.sent_folder' => '']);
        $sentFolder = new FakeFolder('INBOX.Sent');
        $t = $this->office(imap: new FakeMailbox(folders: [new FakeFolder('INBOX'), $sentFolder]));

        $this->assertSame('<abc-2@seaservint.com>', $t->send(Mailbox::where('key', 'office')->sole(), $this->outgoing())->messageId);
        $this->assertCount(0, $sentFolder->getMessages());
    }

    public function test_agency_mailbox_connects_with_its_own_settings_and_hides_its_password(): void
    {
        config(['mailboxes.agency.password' => 'agency-pw-123']);
        $keys = [];
        $t = new OfficeTransport(
            function (string $key) use (&$keys) {
                $keys[] = $key;

                return new class extends EsmtpTransport
                {
                    public function start(): void
                    {
                        throw new TransportException('auth failed for agency-pw-123');
                    }
                };
            },
            fn () => new FakeMailbox(folders: [new FakeFolder('INBOX')]),
        );

        try {
            $t->send(Mailbox::where('key', 'agency')->sole(), $this->outgoing());
            $this->fail('expected the error');
        } catch (MailNotSent $e) {
            $this->assertStringNotContainsString('agency-pw-123', $e->getMessage());
        }
        $this->assertSame(['agency'], $keys);
        $this->assertSame('Agency', Mailbox::where('key', 'agency')->sole()->label());
    }

    public function test_failed_copy_to_sent_folder_does_not_fail_the_send(): void
    {
        $t = $this->office(imap: new FakeMailbox(folders: [new FakeFolder('INBOX')]));

        $this->assertSame('<abc-2@seaservint.com>', $t->send(Mailbox::where('key', 'office')->sole(), $this->outgoing())->messageId);
    }

    public function test_smtp_errors_are_classified(): void
    {
        $cases = [
            [new TransportException('Connection could not be established'), null, MailNotSent::class],
            [new TransportException('Failed to authenticate', 535), null, MailNotSent::class],
            [null, new UnexpectedResponseException('550 5.1.1 User unknown', 550), MailNotSent::class],
            [null, new UnexpectedResponseException('451 Try again later', 451), MailNotSent::class],
            [null, new TransportException('Connection to "mail" has been closed unexpectedly.'), MailOutcomeUnknown::class],
        ];

        foreach ($cases as [$start, $send, $expected]) {
            try {
                $this->sendWith($this->office($start, $send));
                $this->fail("expected {$expected}");
            } catch (MailNotSent|MailOutcomeUnknown $e) {
                $this->assertInstanceOf($expected, $e, $e->getMessage());
            }
        }
    }

    public function test_recipient_refusals_are_told_apart_from_other_refusals(): void
    {
        $rcpt = new UnexpectedResponseException('Expected response code "250/251/252" but got code "550", with message "550 5.1.1 No such user".', 550);
        $data = new UnexpectedResponseException('Expected response code "250" but got code "550", with message "550 Spam detected".', 550);

        foreach ([[$rcpt, MailRejected::class], [$data, MailNotSent::class]] as [$error, $expected]) {
            try {
                $this->sendWith($this->office(null, $error));
                $this->fail("expected {$expected}");
            } catch (MailNotSent $e) {
                $this->assertSame($expected, $e::class);
            }
        }

        $this->expectException(MailRejected::class);
        $this->office()->send(Mailbox::where('key', 'office')->sole(), $this->outgoing(['to' => 'user@localhost']));
    }

    public function test_errors_never_show_the_password(): void
    {
        try {
            $this->sendWith($this->office(new TransportException('Failed with pw-secret-123', 535)));
        } catch (MailNotSent $e) {
            $this->assertStringNotContainsString('pw-secret-123', $e->getMessage());
        }
    }

    private static function raw(string $from, string $subject, string $id, string $body, string $extra = ''): string
    {
        return "From: {$from}\r\nTo: office@seaservint.com\r\nSubject: {$subject}\r\nMessage-ID: <{$id}>\r\n"
            ."Date: Tue, 01 Dec 2026 10:00:00 +0600\r\n{$extra}Content-Type: text/plain; charset=utf-8\r\n\r\n{$body}\r\n";
    }

    public function test_fetch_reads_inbox_and_spam_folders(): void
    {
        $inbox = new FakeFolder('INBOX', messages: [
            new FakeMessage(7, contents: self::raw('Rahim <Buyer@Example.com>', 'Re: Hello', 'r1@example.com', 'Yes please',
                "In-Reply-To: <abc-1@seaservint.com>\r\nReferences: <abc-0@seaservint.com> <abc-1@seaservint.com>\r\n")),
        ]);
        $spam = new FakeFolder('INBOX.spam', messages: [
            new FakeMessage(3, contents: self::raw('other@example.com', 'Re: Hello', 'r2@example.com', 'From spam')),
        ]);
        $mailbox = Mailbox::where('key', 'office')->sole();
        $t = $this->office(imap: new FakeMailbox(folders: [$inbox, $spam]));

        $result = $t->fetch($mailbox);

        $this->assertCount(2, $result->mails);
        $first = $result->mails[0];
        $this->assertSame('INBOX:0:7', $first->remoteId);
        $this->assertSame('<r1@example.com>', $first->messageId);
        $this->assertSame('buyer@example.com', $first->from);
        $this->assertSame('Yes please', trim($first->body));
        $this->assertSame(['<abc-1@seaservint.com>', '<abc-0@seaservint.com>'], $first->referencedIds);
        $this->assertNull($first->threadId);
        $this->assertSame('INBOX.spam:0:3', $result->mails[1]->remoteId);
        $this->assertSame(['INBOX' => ['validity' => 0, 'uid' => 7], 'INBOX.spam' => ['validity' => 0, 'uid' => 3]], json_decode($result->cursor, true));

        $mailbox->update(['sync_cursor' => $result->cursor]);
        $inbox->addMessage(new FakeMessage(9, contents: self::raw('buyer@example.com', 'Re: Hello', 'r3@example.com', 'One more')));
        $again = $t->fetch($mailbox->fresh());
        $this->assertSame(['INBOX:0:9'], array_map(fn ($m) => $m->remoteId, $again->mails));
    }

    public function test_fetch_turns_html_only_mail_into_text(): void
    {
        $html = "From: buyer@example.com\r\nSubject: Re: Hello\r\nMessage-ID: <h1@example.com>\r\nContent-Type: text/html; charset=utf-8\r\n\r\n<p>Yes&nbsp;please<br>call me</p><script>x()</script>\r\n";
        $t = $this->office(imap: new FakeMailbox(folders: [new FakeFolder('INBOX', messages: [new FakeMessage(1, contents: $html)])]));

        $mail = $t->fetch(Mailbox::where('key', 'office')->sole())->mails[0];

        $this->assertStringContainsString("Yes\u{a0}please\ncall me", $mail->body);
        $this->assertStringNotContainsString('<', $mail->body);
        $this->assertStringNotContainsString('x()', $mail->body);
    }

    public function test_fetch_marks_bounces(): void
    {
        $dsn = self::raw('MAILER-DAEMON@seaservint.com', 'Undelivered Mail Returned to Sender', 'b1@seaservint.com',
            "Final-Recipient: rfc822; gone@example.com\r\nStatus: 5.1.1");
        $t = $this->office(imap: new FakeMailbox(folders: [new FakeFolder('INBOX', messages: [new FakeMessage(1, contents: $dsn)])]));

        $mail = $t->fetch(Mailbox::where('key', 'office')->sole())->mails[0];

        $this->assertTrue($mail->isBounce);
        $this->assertSame('gone@example.com', $mail->bouncedAddress);
    }
}
