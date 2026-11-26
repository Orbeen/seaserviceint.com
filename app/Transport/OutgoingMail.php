<?php

namespace App\Transport;

final readonly class OutgoingMail
{
    /** @param list<string> $references earlier Message-IDs, oldest first, with angle brackets */
    public function __construct(
        public string $to,
        public string $subject,
        public string $body,
        public string $messageId,
        public ?string $inReplyTo = null,
        public array $references = [],
        public ?string $threadId = null,
        public ?string $unsubscribeUrl = null,
    ) {}
}
