<?php

namespace App\Transport;

use InvalidArgumentException;
use Symfony\Component\Mime\Email;

/**
 * Builds the plain-text email both transports send. We set the Message-ID
 * ourselves so the next follow-up can thread to it (Gmail may still replace
 * it; GmailTransport reads the real one back).
 *
 * Header injection: every header value is refused if it holds a line break,
 * before anything is built.
 */
class MimeFactory
{
    public static function make(string $from, OutgoingMail $mail): Email
    {
        $headerValues = [$from, $mail->to, $mail->subject, $mail->messageId, (string) $mail->inReplyTo, (string) $mail->unsubscribeUrl, ...$mail->references];
        foreach ($headerValues as $value) {
            if (preg_match('/[\r\n]/', $value)) {
                throw new InvalidArgumentException('Email header values must be on one line.');
            }
        }
        if (filter_var($mail->to, FILTER_VALIDATE_EMAIL) === false) {
            throw new InvalidArgumentException('The recipient is not a valid email address.');
        }

        $email = (new Email)
            ->from($from)
            ->to($mail->to)
            ->subject($mail->subject)
            ->text($mail->body, 'utf-8');

        $headers = $email->getHeaders();
        $headers->addIdHeader('Message-ID', self::bare($mail->messageId));
        if (filled($mail->inReplyTo)) {
            $headers->addIdHeader('In-Reply-To', self::bare($mail->inReplyTo));
        }
        if ($mail->references !== []) {
            $headers->addIdHeader('References', array_map(self::bare(...), $mail->references));
        }
        if (filled($mail->unsubscribeUrl)) {
            $headers->addTextHeader('List-Unsubscribe', '<'.$mail->unsubscribeUrl.'>');
            $headers->addTextHeader('List-Unsubscribe-Post', 'List-Unsubscribe=One-Click');
        }

        return $email;
    }

    /** Symfony wants ids without angle brackets. */
    private static function bare(string $id): string
    {
        return trim($id, " \t<>");
    }
}
