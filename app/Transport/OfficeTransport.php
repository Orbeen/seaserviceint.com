<?php

namespace App\Transport;

use App\Models\Mailbox;
use App\Replies\ReplyProcessor;
use Carbon\CarbonImmutable;
use Closure;
use DirectoryTree\ImapEngine\Address;
use DirectoryTree\ImapEngine\Mailbox as ImapMailbox;
use DirectoryTree\ImapEngine\MailboxInterface;
use DirectoryTree\ImapEngine\MessageInterface;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;
use Symfony\Component\Mailer\Exception\UnexpectedResponseException;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mailer\Transport\Smtp\SmtpTransport;
use Symfony\Component\Mime\Exception\RfcComplianceException;
use Throwable;

/**
 * The domain mailboxes (office@, agency@): send over SMTP (465), read INBOX and
 * the spam folders over IMAP (993). Settings per key in config/mailboxes.php,
 * passwords in .env. The test closures receive the mailbox key.
 *
 * Send outcome: a failure to connect or sign in, or a 4xx/5xx answer, means
 * the server did not take the mail (MailNotSent). Anything else after the
 * hand-over started (dropped connection, timeout) may have been delivered
 * (MailOutcomeUnknown). A copy is saved to the Sent folder; if that fails the
 * send still counts.
 *
 * Reading leaves mail unread. The cursor is JSON {folder: {validity, uid}};
 * a first run or a changed UIDVALIDITY reads the last day again (duplicates
 * are skipped by remote id).
 */
class OfficeTransport implements MailTransport
{
    private Closure $smtp;

    private Closure $imap;

    public function __construct(?Closure $smtp = null, ?Closure $imap = null)
    {
        $this->smtp = $smtp ?? fn (string $key): SmtpTransport => $this->makeSmtp($key);
        $this->imap = $imap ?? fn (string $key): MailboxInterface => $this->makeImap($key);
    }

    public function send(Mailbox $mailbox, OutgoingMail $mail): SentMail
    {
        try {
            $email = MimeFactory::make($mailbox->address, $mail);
        } catch (InvalidArgumentException|RfcComplianceException $e) {
            throw new MailRejected($e->getMessage());
        }

        $smtp = ($this->smtp)($mailbox->key);
        try {
            $smtp->start();
        } catch (Throwable $e) {
            throw new MailNotSent($this->clean('Could not connect or sign in: '.$e->getMessage()));
        }

        try {
            $sent = $smtp->send($email);
        } catch (UnexpectedResponseException $e) {
            // A 5xx answer to RCPT TO (Symfony expected 250/251/252) refuses the address itself.
            if ($e->getCode() >= 500 && str_contains($e->getMessage(), '"250/251/252"')) {
                throw new MailRejected($this->clean('The address was refused: '.$e->getMessage()));
            }
            throw new MailNotSent($this->clean('The server refused the email: '.$e->getMessage()));
        } catch (Throwable $e) {
            throw new MailOutcomeUnknown($this->clean('The connection broke while sending: '.$e->getMessage()));
        } finally {
            try {
                $smtp->stop();
            } catch (Throwable) {
            }
        }

        $this->keepCopy($mailbox->key, $sent?->toString() ?? $email->toString());

        return new SentMail($mail->messageId);
    }

    public function fetch(Mailbox $mailbox): FetchResult
    {
        $cursor = json_decode((string) $mailbox->sync_cursor, true) ?: [];
        $next = [];
        $mails = [];
        $imap = null;

        try {
            $imap = ($this->imap)($mailbox->key);
            foreach (config("mailboxes.{$mailbox->key}.folders") as $path) {
                $folder = $imap->folders()->find($path);
                if ($folder === null) {
                    continue;
                }
                $validity = (int) ($folder->status()['UIDVALIDITY'] ?? 0);
                $known = $cursor[$path] ?? null;
                $lastUid = ($known && (int) $known['validity'] === $validity) ? (int) $known['uid'] : null;

                $query = $folder->messages()->leaveUnread()->withHeaders()->withBody();
                $lastUid === null ? $query->since(now()->subDay()) : $query->uid($lastUid + 1, INF);

                $maxUid = $lastUid ?? 0;
                foreach ($query->get() as $message) {
                    // "UID n:*" always returns the newest message, even when it is older than n.
                    if ($lastUid !== null && $message->uid() <= $lastUid) {
                        continue;
                    }
                    $mails[] = $this->toIncoming($path, $validity, $message);
                    $maxUid = max($maxUid, $message->uid());
                }
                $next[$path] = ['validity' => $validity, 'uid' => $maxUid];
            }
        } catch (Throwable $e) {
            throw new RuntimeException($this->clean('IMAP: '.$e->getMessage()));
        } finally {
            try {
                $imap?->disconnect();
            } catch (Throwable) {
            }
        }

        return new FetchResult($mails, json_encode($next));
    }

    public function test(Mailbox $mailbox): void
    {
        try {
            $smtp = ($this->smtp)($mailbox->key);
            $smtp->start();
            $smtp->stop();
        } catch (Throwable $e) {
            throw new RuntimeException($this->clean('Sending (SMTP): '.$e->getMessage()));
        }

        try {
            $imap = ($this->imap)($mailbox->key);
            $imap->connect();
            $imap->inbox()->status();
            $imap->disconnect();
        } catch (Throwable $e) {
            throw new RuntimeException($this->clean('Reading (IMAP): '.$e->getMessage()));
        }
    }

    private const INBOX_PAGE = 25;

    public function inbox(Mailbox $mailbox, ?string $page): array
    {
        $page = max(1, (int) $page);

        return $this->withInbox($mailbox, function ($inbox) use ($page) {
            $query = $inbox->messages()->leaveUnread()->withHeaders()->setFetchOrderDesc();
            $total = $query->count();
            $mails = $query->limit(self::INBOX_PAGE, $page)->get()
                ->sortByDesc(fn (MessageInterface $m) => $m->uid())
                ->take(self::INBOX_PAGE)
                ->map(fn (MessageInterface $m) => [
                    'id' => (string) $m->uid(),
                    'from' => self::address($m->from()),
                    'subject' => (string) $m->subject(),
                    'date' => $m->date() ? CarbonImmutable::instance($m->date())->setTimezone(config('app.timezone')) : null,
                ])->values()->all();

            return ['mails' => $mails, 'next' => $page * self::INBOX_PAGE < $total ? (string) ($page + 1) : null];
        });
    }

    public function inboxMessage(Mailbox $mailbox, string $id): ?array
    {
        if (! ctype_digit($id)) {
            return null;
        }

        return $this->withInbox($mailbox, function ($inbox) use ($id) {
            $m = $inbox->messages()->leaveUnread()->withHeaders()->withBody()->find((int) $id);
            if ($m === null) {
                return null;
            }
            $text = $m->text();

            return [
                'from' => self::address($m->from()),
                'to' => implode(', ', array_map(self::address(...), $m->to())),
                'subject' => (string) $m->subject(),
                'date' => $m->date() ? CarbonImmutable::instance($m->date())->setTimezone(config('app.timezone')) : null,
                'body' => filled($text) ? $text : MailText::fromHtml((string) $m->html()),
            ];
        });
    }

    /** "Rahim <rahim@ocean.test>", or just the address when there is no name. */
    private static function address(?Address $a): string
    {
        return $a === null ? '' : (filled($a->name()) ? "{$a->name()} <{$a->email()}>" : $a->email());
    }

    private function withInbox(Mailbox $mailbox, Closure $work): mixed
    {
        $imap = null;
        try {
            $imap = ($this->imap)($mailbox->key);

            return $work($imap->inbox());
        } catch (Throwable $e) {
            throw new RuntimeException($this->clean('IMAP: '.$e->getMessage()));
        } finally {
            try {
                $imap?->disconnect();
            } catch (Throwable) {
            }
        }
    }

    private function toIncoming(string $path, int $validity, MessageInterface $m): IncomingMail
    {
        $from = $m->from()?->email() ?? '';
        $subject = (string) $m->subject();
        $text = $m->text();
        $body = filled($text) ? $text : MailText::fromHtml((string) $m->html());

        $headers = [];
        foreach (['Auto-Submitted', 'X-Autoreply', 'X-Autorespond', 'X-Autoresponder', 'Precedence', 'X-Failed-Recipients', 'Content-Type'] as $name) {
            $value = $m->header($name)?->getRawValue();
            if ($value !== null) {
                $headers[$name] = $value;
            }
        }
        $kind = (new IncomingClassifier)->classify($from, $subject, $headers, (string) $m);

        $ids = $m->inReplyTo();
        foreach ($m->header('References')?->getParts() ?? [] as $part) {
            $ids[] = $part->getValue();
        }

        return new IncomingMail(
            remoteId: "{$path}:{$validity}:{$m->uid()}",
            messageId: filled($m->messageId()) ? ReplyProcessor::id($m->messageId()) : null,
            threadId: null,
            from: ReplyProcessor::address($from),
            subject: $subject,
            body: $body,
            referencedIds: array_values(array_unique(array_map(ReplyProcessor::id(...), array_filter($ids)))),
            receivedAt: CarbonImmutable::instance($m->date() ?? now()),
            isAutoReply: $kind['isAutoReply'],
            isBounce: $kind['isBounce'],
            bouncedAddress: $kind['bouncedAddress'],
        );
    }

    private function keepCopy(string $key, string $raw): void
    {
        // Empty = the server keeps its own copy (Gmail / Google Workspace does for SMTP).
        if (blank(config("mailboxes.{$key}.sent_folder"))) {
            return;
        }
        try {
            $imap = ($this->imap)($key);
            $folder = $imap->folders()->find((string) config("mailboxes.{$key}.sent_folder"));
            if ($folder === null) {
                Log::warning("{$key} mailbox: no Sent folder named ".config("mailboxes.{$key}.sent_folder").'; no copy saved.');

                return;
            }
            $folder->messages()->append($raw, ['\\Seen']);
            $imap->disconnect();
        } catch (Throwable $e) {
            Log::warning($this->clean("{$key} mailbox: could not save a copy in Sent: ".$e->getMessage()));
        }
    }

    private function makeSmtp(string $key): SmtpTransport
    {
        $c = config("mailboxes.{$key}");
        $smtp = new EsmtpTransport($c['smtp_host'], $c['smtp_port'], $c['smtp_port'] === 465 ? true : null);
        $smtp->setUsername($c['address']);
        $smtp->setPassword((string) $c['password']);
        $smtp->setLocalDomain(parse_url((string) config('app.url'), PHP_URL_HOST) ?: 'localhost');
        $smtp->getStream()->setTimeout(30);

        return $smtp;
    }

    private function makeImap(string $key): MailboxInterface
    {
        $c = config("mailboxes.{$key}");

        return new ImapMailbox([
            'host' => $c['imap_host'],
            'port' => $c['imap_port'],
            'encryption' => 'ssl',
            'username' => $c['address'],
            'password' => (string) $c['password'],
            'timeout' => 30,
        ]);
    }

    /** Error text for the screen and logs: never a password, never too long. */
    private function clean(string $message): string
    {
        $passwords = array_filter([(string) config('mailboxes.office.password'), (string) config('mailboxes.agency.password')]);

        return Str::limit(str_replace($passwords, '[hidden]', $message), 400);
    }
}
