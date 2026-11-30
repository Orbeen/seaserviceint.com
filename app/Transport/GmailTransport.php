<?php

namespace App\Transport;

use App\Models\Mailbox;
use App\Models\Message;
use App\Replies\ReplyProcessor;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;
use Symfony\Component\Mime\Exception\RfcComplianceException;
use Throwable;

/**
 * seaservint@gmail.com through the Gmail REST API (no SDK).
 *
 * Send outcome: a 4xx answer means Gmail did not take the mail (MailNotSent);
 * a 5xx answer or no answer may still have sent it (MailOutcomeUnknown).
 * Gmail can replace our Message-ID, so the real one is read back; if that
 * read fails the mail still counts as sent.
 *
 * Reading: the cursor holds the epoch second the last read started and the ids
 * it listed. Each read lists mail after that second - 1 hour, Spam and Trash
 * included, without our own sent mail; ids already stored or already listed
 * last time are not fetched again.
 */
class GmailTransport implements MailTransport
{
    private const OVERLAP_SECONDS = 3600;

    private const MAX_LIST = 1000;

    public function __construct(private GmailAuth $auth) {}

    public function send(Mailbox $mailbox, OutgoingMail $mail): SentMail
    {
        try {
            $raw = rtrim(strtr(base64_encode(MimeFactory::make($mailbox->address, $mail)->toString()), '+/', '-_'), '=');
        } catch (InvalidArgumentException|RfcComplianceException $e) {
            throw new MailRejected($e->getMessage());
        }
        try {
            $token = $this->auth->accessToken($mailbox);
        } catch (Throwable $e) {
            throw new MailNotSent(Str::limit($e->getMessage(), 400));
        }

        $payload = ['raw' => $raw];
        if (filled($mail->threadId)) {
            $payload['threadId'] = $mail->threadId;
        }

        try {
            $response = Http::withToken($token)->timeout(40)->post(GmailAuth::API.'/messages/send', $payload);
        } catch (Throwable $e) {
            throw new MailOutcomeUnknown('No answer from Gmail: '.Str::limit($e->getMessage(), 300));
        }
        if ($response->clientError()) {
            if ($response->status() === 401) {
                $this->auth->forgetAccessToken($mailbox);
            }
            if ($response->status() === 400 && preg_match('/invalid (to|recipient)|recipient address/i', (string) $response->json('error.message'))) {
                throw new MailRejected('Gmail refused the address: '.GmailAuth::describe($response));
            }
            throw new MailNotSent('Gmail refused the email: '.GmailAuth::describe($response));
        }
        $id = $response->json('id');
        if (! $response->successful() || ! is_string($id)) {
            throw new MailOutcomeUnknown('Gmail answered '.GmailAuth::describe($response).'; the email may have been sent.');
        }

        return new SentMail($this->realMessageId($token, $id) ?? $mail->messageId, $id, $response->json('threadId'));
    }

    public function fetch(Mailbox $mailbox): FetchResult
    {
        try {
            $token = $this->auth->accessToken($mailbox);
            $startedAt = now()->timestamp;
            // Cursor: {"after": epoch, "seen": ids listed last time}; older versions stored only the epoch.
            $cursor = json_decode((string) $mailbox->sync_cursor, true);
            $seen = is_array($cursor) ? ($cursor['seen'] ?? []) : [];
            $since = is_array($cursor) ? ($cursor['after'] ?? null) : $mailbox->sync_cursor;
            $after = (int) ($since ?: now()->subDay()->timestamp) - self::OVERLAP_SECONDS;

            $ids = [];
            $page = null;
            do {
                $list = $this->get($token, '/messages', array_filter([
                    'q' => "after:{$after} -in:sent -in:drafts -in:chats",
                    'includeSpamTrash' => 'true',
                    'maxResults' => 100,
                    'pageToken' => $page,
                ]));
                foreach ($list['messages'] ?? [] as $item) {
                    $ids[] = (string) $item['id'];
                }
                $page = $list['nextPageToken'] ?? null;
            } while ($page && count($ids) < self::MAX_LIST);

            $known = Message::where('mailbox_id', $mailbox->id)->whereIn('remote_id', $ids)->pluck('remote_id')->all();
            $mails = [];
            // Mail listed last time was already looked at (the cursor is saved only after processing), so skip it.
            foreach (array_diff(array_unique($ids), $known, $seen) as $id) {
                $mails[] = $this->toIncoming($this->get($token, '/messages/'.rawurlencode($id), ['format' => 'full']));
            }
        } catch (Throwable $e) {
            throw new RuntimeException('Gmail: '.Str::limit($e->getMessage(), 400));
        }

        return new FetchResult($mails, json_encode(['after' => $startedAt, 'seen' => array_values(array_unique($ids))]));
    }

    public function test(Mailbox $mailbox): void
    {
        $profile = $this->get($this->auth->accessToken($mailbox), '/profile');
        if (mb_strtolower((string) ($profile['emailAddress'] ?? '')) !== mb_strtolower($mailbox->address)) {
            throw new RuntimeException('Connected to a different Gmail account. Connect Gmail again.');
        }
    }

    public function inbox(Mailbox $mailbox, ?string $page): array
    {
        try {
            $token = $this->auth->accessToken($mailbox);
            $list = $this->get($token, '/messages', array_filter(['labelIds' => 'INBOX', 'maxResults' => 25, 'pageToken' => $page]));
            $mails = [];
            // In parallel: one request per email, 25 one after another took about 12 seconds.
            $responses = Http::pool(fn ($pool) => array_map(
                fn ($item) => $pool->withToken($token)->timeout(30)
                    ->get(GmailAuth::API.'/messages/'.rawurlencode((string) $item['id']), ['format' => 'metadata', 'metadataHeaders' => ['From', 'Subject']]),
                $list['messages'] ?? [],
            ));
            foreach ($responses as $response) {
                if (! $response instanceof \Illuminate\Http\Client\Response || $response->failed()) {
                    throw new RuntimeException($response instanceof \Illuminate\Http\Client\Response ? GmailAuth::describe($response) : 'No answer from Gmail.');
                }
                $m = (array) $response->json();
                $h = $this->headers($m);
                $mails[] = ['id' => (string) $m['id'], 'from' => $h['from'] ?? '', 'subject' => $h['subject'] ?? '', 'date' => $this->date($m)];
            }
        } catch (Throwable $e) {
            throw new RuntimeException('Gmail: '.Str::limit($e->getMessage(), 400));
        }

        return ['mails' => $mails, 'next' => $list['nextPageToken'] ?? null];
    }

    public function inboxMessage(Mailbox $mailbox, string $id): ?array
    {
        if (! preg_match('/^[A-Za-z0-9]{1,64}$/', $id)) {
            return null;
        }
        try {
            $response = Http::withToken($this->auth->accessToken($mailbox))->timeout(30)
                ->get(GmailAuth::API.'/messages/'.$id, ['format' => 'full']);
            if ($response->status() === 404) {
                return null;
            }
            if ($response->failed()) {
                throw new RuntimeException(GmailAuth::describe($response));
            }
            $m = (array) $response->json();
            $h = $this->headers($m);

            return ['from' => $h['from'] ?? '', 'to' => $h['to'] ?? '', 'subject' => $h['subject'] ?? '', 'date' => $this->date($m), 'body' => $this->toIncoming($m)->body];
        } catch (Throwable $e) {
            throw new RuntimeException('Gmail: '.Str::limit($e->getMessage(), 400));
        }
    }

    /** @return array<string, string> lowercased header names */
    private function headers(array $message): array
    {
        $headers = [];
        foreach ($message['payload']['headers'] ?? [] as $header) {
            $headers[strtolower($header['name'] ?? '')] ??= (string) ($header['value'] ?? '');
        }

        return $headers;
    }

    private function date(array $message): ?CarbonImmutable
    {
        return isset($message['internalDate'])
            ? CarbonImmutable::createFromTimestampMs((int) $message['internalDate'])->setTimezone(config('app.timezone'))
            : null;
    }

    private function realMessageId(string $token, string $id): ?string
    {
        try {
            $response = Http::withToken($token)->timeout(20)
                ->get(GmailAuth::API.'/messages/'.rawurlencode($id), ['format' => 'metadata', 'metadataHeaders' => 'Message-ID']);
            foreach ($response->successful() ? ($response->json('payload.headers') ?? []) : [] as $header) {
                if (strcasecmp($header['name'] ?? '', 'Message-ID') === 0 && filled($header['value'] ?? null)) {
                    return ReplyProcessor::id($header['value']);
                }
            }
        } catch (Throwable) {
        }

        return null;
    }

    private function get(string $token, string $path, array $query = []): array
    {
        $response = Http::withToken($token)->timeout(30)->get(GmailAuth::API.$path, $query);
        if ($response->failed()) {
            throw new RuntimeException(GmailAuth::describe($response));
        }

        return (array) $response->json();
    }

    private function toIncoming(array $message): IncomingMail
    {
        $headers = [];
        foreach ($message['payload']['headers'] ?? [] as $header) {
            $headers[strtolower($header['name'] ?? '')] ??= (string) ($header['value'] ?? '');
        }

        $parts = ['plain' => [], 'html' => [], 'other' => []];
        $this->walk($message['payload'] ?? [], $parts);
        $body = $parts['plain'] !== [] ? implode("\n", $parts['plain']) : MailText::fromHtml(implode("\n", $parts['html']));

        $from = ReplyProcessor::address($headers['from'] ?? '');
        $subject = $headers['subject'] ?? '';
        $kind = (new IncomingClassifier)->classify($from, $subject, $headers, implode("\n", array_merge(...array_values($parts))));

        $ids = preg_split('/\s+/', trim(($headers['in-reply-to'] ?? '').' '.($headers['references'] ?? '')), -1, PREG_SPLIT_NO_EMPTY);

        return new IncomingMail(
            remoteId: (string) $message['id'],
            messageId: filled($headers['message-id'] ?? null) ? ReplyProcessor::id($headers['message-id']) : null,
            threadId: $message['threadId'] ?? null,
            from: $from,
            subject: $subject,
            body: $body,
            referencedIds: array_values(array_unique(array_map(ReplyProcessor::id(...), $ids))),
            receivedAt: isset($message['internalDate'])
                ? CarbonImmutable::createFromTimestampMs((int) $message['internalDate'])->setTimezone(config('app.timezone'))
                : CarbonImmutable::now(),
            isAutoReply: $kind['isAutoReply'],
            isBounce: $kind['isBounce'],
            bouncedAddress: $kind['bouncedAddress'],
        );
    }

    /** Collect the text parts of a Gmail payload tree; attachments are skipped. */
    private function walk(array $part, array &$out): void
    {
        $data = $part['body']['data'] ?? null;
        if (is_string($data) && blank($part['filename'] ?? null)) {
            $text = (string) base64_decode(strtr($data, '-_', '+/'));
            $charset = $this->charset($part);
            if ($charset !== null && $charset !== 'utf-8' && $charset !== 'us-ascii') {
                try {
                    $text = mb_convert_encoding($text, 'UTF-8', $charset);
                } catch (Throwable) {
                }
            }
            $type = strtolower($part['mimeType'] ?? '');
            $out[$type === 'text/plain' ? 'plain' : ($type === 'text/html' ? 'html' : 'other')][] = $text;
        }
        foreach ($part['parts'] ?? [] as $child) {
            $this->walk($child, $out);
        }
    }

    private function charset(array $part): ?string
    {
        foreach ($part['headers'] ?? [] as $header) {
            if (strcasecmp($header['name'] ?? '', 'Content-Type') === 0 && preg_match('/charset="?([\w.-]+)/i', $header['value'] ?? '', $m)) {
                return strtolower($m[1]);
            }
        }

        return null;
    }
}
