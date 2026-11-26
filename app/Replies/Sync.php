<?php

namespace App\Replies;

use App\Models\Mailbox;
use App\Transport\Transports;

/** Reads new mail for one mailbox. Throws when the mailbox cannot be read. */
class Sync
{
    public function run(Mailbox $mailbox): void
    {
        Transports::for($mailbox)->fetch($mailbox);
    }
}
