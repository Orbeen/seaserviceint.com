<?php

namespace App\Transport;

/** What the mailbox reports back. Gmail may replace our Message-ID with its own. */
final readonly class SentMail
{
    public function __construct(
        public string $messageId,
        public ?string $remoteId = null,
        public ?string $threadId = null,
    ) {}
}
