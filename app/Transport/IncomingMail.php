<?php

namespace App\Transport;

use Carbon\CarbonImmutable;

final readonly class IncomingMail
{
    /** @param list<string> $referencedIds Message-IDs from In-Reply-To and References, with angle brackets */
    public function __construct(
        public string $remoteId,
        public ?string $messageId,
        public ?string $threadId,
        public string $from,
        public string $subject,
        public string $body,
        public array $referencedIds,
        public CarbonImmutable $receivedAt,
        public bool $isAutoReply = false,
        public bool $isBounce = false,
        public ?string $bouncedAddress = null,
    ) {}
}
