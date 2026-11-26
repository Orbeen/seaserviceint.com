<?php

namespace App\Replies;

use App\Models\Mailbox;
use App\Transport\Transports;
use Illuminate\Support\Str;
use Throwable;

/**
 * Reads new mail for one mailbox and files it. The cursor moves only after
 * every mail was processed, so a crash re-reads (duplicates are skipped by
 * remote id) instead of losing mail. Throws when the mailbox cannot be read.
 */
class Sync
{
    public function __construct(private ReplyProcessor $processor) {}

    public function run(Mailbox $mailbox): void
    {
        try {
            $result = Transports::for($mailbox)->fetch($mailbox);
            foreach ($result->mails as $mail) {
                $this->processor->process($mailbox, $mail);
            }
        } catch (Throwable $e) {
            $mailbox->update(['last_error' => 'Could not read mail: '.Str::limit($e->getMessage(), 400)]);

            throw $e;
        }

        $mailbox->update(['sync_cursor' => $result->cursor, 'last_synced_at' => now(), 'last_error' => null]);
    }

    /** Every connected mailbox; one failing mailbox does not stop the other. */
    public function runAll(): void
    {
        foreach (Mailbox::orderBy('key')->get() as $mailbox) {
            if (! $mailbox->isConnected()) {
                continue;
            }
            try {
                $this->run($mailbox);
            } catch (Throwable $e) {
                report($e);
            }
        }
    }
}
