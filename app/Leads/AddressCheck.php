<?php

namespace App\Leads;

use App\Enums\LeadStatus;
use App\Enums\MessageStatus;
use App\Models\Lead;
use App\Models\Setting;
use Illuminate\Support\Str;
use Throwable;

/**
 * Asks an address's mail server whether the mailbox exists, without sending
 * mail: EHLO, MAIL FROM, RCPT TO, then a made-up address to spot servers that
 * accept everything, then QUIT.
 *
 * Only a reply that plainly says "no such mailbox" is 'invalid', because an
 * invalid address stops the lead for good (Bounced, never added again).
 * Policy blocks (5.7.x), 4xx, timeouts and catch-all servers are 'unknown'.
 */
class AddressCheck
{
    public const VALID = 'valid';

    public const INVALID = 'invalid';

    public const UNKNOWN = 'unknown';

    private const RUN_SECONDS = 25;

    private const PER_DAY = 300; // shortcut: one cap for the shared VPS IP, raise only after weeks of clean checks

    private const TIMEOUT = 10;

    public const MAX_NAMES = 15; // names asked per domain: more looks like harvesting addresses

    /** Checks unchecked active leads (cron, every minute), one address once even when several leads share it. */
    public function run(): int
    {
        $deadline = now()->addSeconds(self::RUN_SECONDS);
        $left = self::PER_DAY - Lead::where('email_checked_at', '>=', today())->distinct()->count('email');
        $done = 0;
        while ($left-- > 0 && now()->lt($deadline)) {
            $email = Lead::whereNull('email_checked_at')->whereNotNull('email')
                ->where('status', LeadStatus::Active->value)->orderBy('id')->value('email');
            if ($email === null) {
                break;
            }
            [$result, $reply] = $this->check($email);
            $this->record($email, $result, $reply);
            $done++;
        }

        return $done;
    }

    /** Saves the result on every lead of the address; with stopping on, an invalid address is treated as a bounce. */
    public function record(string $email, string $result, string $reply): void
    {
        Lead::where('email', $email)->update([
            'email_check' => $result, 'email_check_reply' => Str::limit($reply, 250), 'email_checked_at' => now(),
        ]);
        if ($result === self::INVALID && self::stops()) {
            Lead::where('email', $email)->where('status', LeadStatus::Active->value)->first()?->bounced();
        }
    }

    /** "Stop leads whose mailbox does not exist" (Settings › Other); off until the team has seen the results. */
    public static function stops(): bool
    {
        return Setting::text('address_check_stops') === '1';
    }

    /** @return array{0: string, 1: string} the result and the server's own words */
    public function check(string $email): array
    {
        $domain = Str::after($email, '@');
        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return [self::INVALID, 'Not an email address'];
        }
        [$socket, $why, $noServer] = $this->open($domain);
        if ($socket === null) {
            return [$noServer ? self::INVALID : self::UNKNOWN, $why];
        }
        try {
            [$code, $line] = $this->command($socket, "RCPT TO:<{$email}>");
            $result = self::classify($code, $line);
            if ($result === self::VALID) {
                [$fake] = $this->command($socket, 'RCPT TO:<'.self::madeUp()."@{$domain}>");
                if ($fake >= 200 && $fake < 300) {
                    return [self::UNKNOWN, "Accepts any address (catch-all): {$line}"];
                }
            }

            return [$result, $line];
        } catch (Throwable $e) {
            return [self::UNKNOWN, 'Connection dropped: '.$e->getMessage()];
        } finally {
            $this->close($socket);
        }
    }

    /**
     * The Email finder: which of these names exist at the domain, in one conversation.
     * A made-up address goes first; only a server that plainly refuses it is asked
     * the names, and it stops at the first "try later" so we never hammer a server.
     *
     * @param  list<string>  $names  the part before the @, most useful first
     * @return array{0: string, 1: list<string>, 2: string} 'ok' | 'catch_all' | 'unknown', the addresses that exist, the server's words
     */
    public function find(string $domain, array $names): array
    {
        [$socket, $why] = $this->open($domain);
        if ($socket === null) {
            return ['unknown', [], $why];
        }
        $found = [];
        try {
            [$code, $line] = $this->command($socket, 'RCPT TO:<'.self::madeUp()."@{$domain}>");
            if ($code >= 200 && $code < 300) {
                return ['catch_all', [], "Accepts any address: {$line}"];
            }
            if (self::classify($code, $line) !== self::INVALID) {
                return ['unknown', [], $line]; // blocked or "try later": its other answers would mean nothing
            }
            foreach (array_slice($names, 0, self::MAX_NAMES) as $name) {
                [$code, $line] = $this->command($socket, "RCPT TO:<{$name}@{$domain}>");
                if ($code >= 400 && $code < 500) {
                    break;
                }
                if ($code === 250 || $code === 251) {
                    $found[] = "{$name}@{$domain}";
                }
            }

            return ['ok', $found, $line];
        } catch (Throwable $e) {
            return [$found ? 'ok' : 'unknown', $found, 'Connection dropped: '.$e->getMessage()];
        } finally {
            $this->close($socket);
        }
    }

    /**
     * Connects to the domain's mail server and gets as far as RCPT (greeting, EHLO, MAIL FROM).
     *
     * @return array{0: resource|null, 1: string, 2: bool} the socket, or null with the reason (true = the domain has no mail server)
     */
    private function open(string $domain): array
    {
        $hosts = $this->mailHosts($domain);
        if ($hosts === null) {
            return [null, "Could not look up the mail server of {$domain}", false];
        }
        if ($hosts === []) {
            return [null, "{$domain} has no mail server", true];
        }
        $error = '';
        foreach (array_slice($hosts, 0, 2) as $host) {
            $socket = $this->connect($host, $error);
            if ($socket === null) {
                continue;
            }
            try {
                $steps = [220 => null, 250 => 'EHLO '.(gethostname() ?: 'localhost'), 0 => 'MAIL FROM:<verify@'.(parse_url((string) config('app.url'), PHP_URL_HOST) ?: 'localhost').'>'];
                foreach ($steps as $want => $command) {
                    [$code, $line] = $command === null ? $this->reply($socket) : $this->command($socket, $command);
                    if ($code !== ($want ?: 250)) {
                        $this->close($socket);

                        return [null, $line, false];
                    }
                }

                return [$socket, '', false];
            } catch (Throwable $e) {
                $this->close($socket);

                return [null, 'Connection dropped: '.$e->getMessage(), false];
            }
        }

        return [null, "Could not reach {$hosts[0]}: {$error}", false];
    }

    /** @param resource $socket */
    private function close($socket): void
    {
        @fwrite($socket, "QUIT\r\n");
        @fclose($socket);
    }

    private static function madeUp(): string
    {
        return Str::lower(Str::random(16));
    }

    /** One RCPT reply → result. Anything not plainly "this mailbox does not exist" is unknown. */
    public static function classify(int $code, string $line): string
    {
        if ($code === 250 || $code === 251) {
            return self::VALID;
        }
        if (! in_array($code, [550, 551, 553], true) || preg_match('/\b5\.7\.\d+\b/', $line)) {
            return self::UNKNOWN; // 4xx (try later), 5.7.x (our IP or a policy is blocked), anything else
        }
        $noMailbox = preg_match('/\b5\.1\.(1|10)\b|\b5\.4\.1\b/', $line)
            || preg_match('/user unknown|unknown user|does not exist|no such (user|mailbox|recipient)|recipient not found|mailbox not found|unknown recipient|invalid recipient|recipnotfound|\buser\b.{0,80}\bunknown\b/i', $line);

        return $noMailbox ? self::INVALID : self::UNKNOWN;
    }

    /** @return list<string>|null mail servers by preference; [] = the domain has none; null = the lookup failed */
    protected function mailHosts(string $domain): ?array
    {
        $mx = @dns_get_record($domain, DNS_MX);
        if ($mx === false) {
            return null;
        }
        if ($mx !== []) {
            usort($mx, fn ($a, $b) => $a['pri'] <=> $b['pri']);

            return array_column($mx, 'target');
        }

        return @dns_get_record($domain, DNS_A) ? [$domain] : []; // no MX: mail goes to the domain itself
    }

    /** @return resource|null */
    protected function connect(string $host, string &$error)
    {
        $socket = @stream_socket_client("tcp://{$host}:25", $errno, $errstr, self::TIMEOUT);
        if ($socket === false) {
            $error = $errstr ?: "error {$errno}";

            return null;
        }
        stream_set_timeout($socket, self::TIMEOUT);

        return $socket;
    }

    /** @param resource $socket */
    private function command($socket, string $line): array
    {
        fwrite($socket, $line."\r\n");

        return $this->reply($socket);
    }

    /** Reads one reply, joining its continuation lines ("250-..."). @param resource $socket */
    private function reply($socket): array
    {
        $text = [];
        do {
            $line = fgets($socket, 1024);
            if ($line === false) {
                throw new \RuntimeException(stream_get_meta_data($socket)['timed_out'] ? 'timed out' : 'closed');
            }
            $text[] = trim(substr($line, 4));
        } while (($line[3] ?? ' ') === '-');

        return [(int) substr($line, 0, 3), substr($line, 0, 3).' '.implode(' ', array_filter($text))];
    }
}
