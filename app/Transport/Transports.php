<?php

namespace App\Transport;

use App\Models\Mailbox;
use InvalidArgumentException;

/** Resolves a mailbox's transport from the container, so tests can swap in a fake. */
class Transports
{
    public static function for(Mailbox $mailbox): MailTransport
    {
        return app(match ($mailbox->key) {
            'office', 'agency' => OfficeTransport::class,
            'gmail' => GmailTransport::class,
            default => throw new InvalidArgumentException("Unknown mailbox '{$mailbox->key}'."),
        });
    }
}
