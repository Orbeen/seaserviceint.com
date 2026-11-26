<?php

namespace App\Enums;

/**
 * scheduled → sending → sent | failed | unknown, or cancelled when the lead halts.
 * unknown: the mail may or may not have gone out; it is never retried automatically.
 * received: an incoming message.
 */
enum MessageStatus: string
{
    case Scheduled = 'scheduled';
    case Sending = 'sending';
    case Sent = 'sent';
    case Failed = 'failed';
    case Unknown = 'unknown';
    case Cancelled = 'cancelled';
    case Received = 'received';
}
