<?php

namespace App\Transport;

use App\Replies\ReplyProcessor;

/**
 * Decides whether an incoming mail is a real reply, an automatic reply (out of
 * office, delay notice) or a permanent bounce. Only a permanent bounce
 * (DSN status 5.x.x, or a mail-system failure notice) stops a lead as bounced.
 * A mail counts as a delivery notice only when it comes from a mail daemon or
 * its top-level Content-Type is a delivery-status report, so a person cannot
 * turn their own reply into a "bounce" by its wording.
 *
 * @phpstan-type Result array{isAutoReply: bool, isBounce: bool, bouncedAddress: ?string}
 */
class IncomingClassifier
{
    private const DAEMONS = ['mailer-daemon', 'postmaster', 'mail-daemon', 'maildaemon'];

    /**
     * @param  array<string, string|list<string>>  $headers  header name => value; names in any case
     * @param  string  $body  the raw message or its text; DSN fields are read from it
     * @return Result
     */
    public function classify(string $from, string $subject, array $headers, string $body): array
    {
        $h = array_change_key_case(array_map(fn ($v) => is_array($v) ? implode(' ', $v) : (string) $v, $headers));
        $local = strstr(ReplyProcessor::address($from), '@', true) ?: '';
        // Only the real top-level header counts: a person can type these words into a reply.
        $isReport = str_contains(strtolower($h['content-type'] ?? ''), 'report-type=delivery-status');

        if (in_array($local, self::DAEMONS, true) || $isReport) {
            if (preg_match('/^Status:\s*([245])\.\d{1,3}\.\d{1,3}/mi', $body, $m)) {
                $permanent = $m[1] === '5';
            } else {
                $permanent = filled($h['x-failed-recipients'] ?? null)
                    || preg_match('/undeliver|not (be )?delivered|delivery (status notification \(failure\)|has failed|failure)|mail delivery failed|returned mail|failure notice|address not found/i', $subject) === 1;
            }

            return $permanent
                ? ['isAutoReply' => false, 'isBounce' => true, 'bouncedAddress' => $this->failedAddress($h, $body)]
                : ['isAutoReply' => true, 'isBounce' => false, 'bouncedAddress' => null];
        }

        $auto = (filled($h['auto-submitted'] ?? null) && strtolower(trim($h['auto-submitted'])) !== 'no')
            || filled($h['x-autoreply'] ?? null)
            || filled($h['x-autorespond'] ?? null)
            || filled($h['x-autoresponder'] ?? null)
            || in_array(strtolower(trim($h['precedence'] ?? '')), ['auto_reply', 'bulk', 'junk', 'list'], true)
            || preg_match('/^\s*(automatic reply|auto(matic)?[- ]?(reply|response)|out of (the )?office|autoreply|auto:)/i', $subject) === 1
            || $this->isReceipt($h, $subject, $body);

        return ['isAutoReply' => $auto, 'isBounce' => false, 'bouncedAddress' => null];
    }

    /** A read or delivery receipt the mail app sends by itself: kept for reading, but not a reply. */
    private function isReceipt(array $h, string $subject, string $body): bool
    {
        return str_contains(strtolower($h['content-type'] ?? ''), 'report-type=disposition-notification')
            // Outlook, Gmail and others: "Read:", "Not read:", "Delivered:", French "Lu :", German "Gelesen:".
            || preg_match('/^\s*(read|not read|delivered|lu|gelesen|le[ií]do|letto)\s*:/i', $subject) === 1
            || preg_match('/\A\s*Your message\b.{0,400}?\bwas (read|delivered)\b/is', $body) === 1;
    }

    private function failedAddress(array $h, string $body): ?string
    {
        if (filled($h['x-failed-recipients'] ?? null)) {
            return ReplyProcessor::address(trim(explode(',', $h['x-failed-recipients'])[0]));
        }
        if (preg_match('/^(?:Final|Original)-Recipient:\s*rfc822;\s*<?([^\s<>;]+@[^\s<>;]+)>?/mi', $body, $m)) {
            return ReplyProcessor::address($m[1]);
        }

        return null;
    }
}
