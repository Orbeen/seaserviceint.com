<?php

namespace App\Transport;

use App\Models\Mailbox;
use Carbon\CarbonInterface;
use RuntimeException;

/** One sending mailbox: OfficeTransport (SMTP/IMAP) or GmailTransport (Gmail API). */
interface MailTransport
{
    /**
     * @throws MailNotSent when the server refused it before accepting the mail
     * @throws MailOutcomeUnknown when the mail may or may not have gone out
     */
    public function send(Mailbox $mailbox, OutgoingMail $mail): SentMail;

    /** New mail since the mailbox's sync_cursor. @throws RuntimeException */
    public function fetch(Mailbox $mailbox): FetchResult;

    /** Log in without sending. @throws RuntimeException with a readable reason */
    public function test(Mailbox $mailbox): void;

    /**
     * One page of the inbox, newest first, read live for the Inbox page (nothing is stored, mail stays unread).
     *
     * @return array{mails: list<array{id: string, from: string, subject: string, date: ?CarbonInterface}>, next: ?string}
     *
     * @throws RuntimeException
     */
    public function inbox(Mailbox $mailbox, ?string $page): array;

    /**
     * One inbox email in full, or null when there is no such email.
     *
     * @return array{from: string, to: string, subject: string, date: ?CarbonInterface, body: string}|null
     *
     * @throws RuntimeException
     */
    public function inboxMessage(Mailbox $mailbox, string $id): ?array;
}
