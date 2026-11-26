<?php

namespace App\Transport;

final readonly class FetchResult
{
    /** @param list<IncomingMail> $mails */
    public function __construct(
        public array $mails,
        public string $cursor,
    ) {}
}
