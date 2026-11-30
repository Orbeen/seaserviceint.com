<?php

namespace Tests\Support;

use App\Models\Mailbox;
use App\Transport\FetchResult;
use App\Transport\IncomingMail;
use App\Transport\MailTransport;
use App\Transport\OutgoingMail;
use App\Transport\SentMail;
use Throwable;

/**
 * In-memory mailbox for tests. Records sends; `$sendBehaviour` may return a
 * SentMail or throw; `$inbox` is returned by fetch; `$fetchError` makes fetch throw.
 */
class FakeTransport implements MailTransport
{
    /** @var list<OutgoingMail> */
    public array $sent = [];

    public int $fetchCount = 0;

    /** @var list<IncomingMail> */
    public array $inbox = [];

    public ?Throwable $fetchError = null;

    public ?Throwable $sendError = null;

    public ?string $rewriteMessageIdTo = null;

    public function send(Mailbox $mailbox, OutgoingMail $mail): SentMail
    {
        if ($this->sendError) {
            throw $this->sendError;
        }
        $this->sent[] = $mail;
        $n = count($this->sent);

        return new SentMail(
            messageId: $this->rewriteMessageIdTo ?? $mail->messageId,
            remoteId: "{$mailbox->key}-remote-{$n}",
            threadId: $mail->threadId ?? "{$mailbox->key}-thread-{$n}",
        );
    }

    public function fetch(Mailbox $mailbox): FetchResult
    {
        $this->fetchCount++;
        if ($this->fetchError) {
            throw $this->fetchError;
        }
        $mails = $this->inbox;
        $this->inbox = [];

        return new FetchResult($mails, 'cursor-'.$this->fetchCount);
    }

    /** @var array{mails: list<array>, next: ?string} */
    public array $inboxPage = ['mails' => [], 'next' => null];

    /** @var array<string, array> */
    public array $inboxMessages = [];

    public ?Throwable $inboxError = null;

    public function inbox(Mailbox $mailbox, ?string $page): array
    {
        if ($this->inboxError) {
            throw $this->inboxError;
        }

        return $this->inboxPage;
    }

    public function inboxMessage(Mailbox $mailbox, string $id): ?array
    {
        if ($this->inboxError) {
            throw $this->inboxError;
        }

        return $this->inboxMessages[$id] ?? null;
    }

    public ?Throwable $testError = null;

    public function test(Mailbox $mailbox): void
    {
        if ($this->testError) {
            throw $this->testError;
        }
    }
}
