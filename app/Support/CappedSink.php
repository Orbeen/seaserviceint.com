<?php

namespace App\Support;

use GuzzleHttp\Psr7\StreamDecoratorTrait;
use GuzzleHttp\Psr7\Utils;
use Psr\Http\Message\StreamInterface;

/**
 * A response body buffer that refuses to grow past `$max` bytes (LiveLinkCheck, 17 Nov 2026).
 * Used as Guzzle's `sink`: curl writes the DECODED body into it, and a write past the cap is a
 * short write (0 bytes), which makes curl abort the transfer. So a small compressed page that
 * would unpack into a huge one never fills the memory.
 */
final class CappedSink implements StreamInterface
{
    use StreamDecoratorTrait;

    public bool $overflow = false;

    /** The php://temp stream the trait decorates. */
    private StreamInterface $stream;

    private int $written = 0;

    public function __construct(private int $max)
    {
        $this->stream = Utils::streamFor(fopen('php://temp', 'r+'));
    }

    public function write($string): int
    {
        if ($this->written + strlen($string) > $this->max) {
            $this->overflow = true;

            return 0;
        }
        $this->written += strlen($string);

        return $this->stream->write($string);
    }

    /** Everything written, from the start. */
    public function contents(): string
    {
        $this->stream->rewind();

        return $this->stream->getContents();
    }
}
