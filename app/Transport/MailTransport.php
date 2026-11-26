<?php

namespace App\Transport;

use App\Models\Mailbox;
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
}
