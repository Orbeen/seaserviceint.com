<?php

namespace App\Support;

use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Fetches a page of a site we did not choose ourselves: public http(s) hosts only (checked on every
 * redirect, the connection pinned to the checked address), with a timeout and a size cap.
 */
class SafeFetch
{
    public const TIMEOUT_SECONDS = 15;

    public const MAX_BYTES = 2_000_000;

    public const MAX_REDIRECTS = 5;

    /** @return array{0:int, 1:array<string,string>, 2:string} status, lower-cased headers, body (capped) */
    public static function fetch(string $url): array
    {
        for ($hop = 0; $hop <= self::MAX_REDIRECTS; $hop++) {
            $ip = self::publicAddress($url);
            if ($ip === null) {
                throw new \RuntimeException('not a public http(s) address');
            }
            // Pin the connection to the address just checked, under curl's own host key (lower-case;
            // a trailing dot is refused by publicAddress), so a second DNS answer (rebinding) can
            // never send it into the server's own network; then verify curl really used it. No
            // 'stream' option: that would switch Guzzle to its PHP stream handler and ignore the pin.
            $host = strtolower(trim((string) parse_url($url, PHP_URL_HOST), '[]'));
            $port = parse_url($url, PHP_URL_PORT) ?: (strtolower((string) parse_url($url, PHP_URL_SCHEME)) === 'https' ? 443 : 80);
            $pin = $host.':'.$port.':'.(str_contains($ip, ':') ? '['.$ip.']' : $ip);
            $usedIp = null;
            // The body goes into a capped buffer: curl hands it the DECODED bytes, and a short write
            // past MAX_BYTES makes curl abort the transfer, so a small compressed page that would
            // unpack into a huge one never fills the memory.
            $sink = new CappedSink(self::MAX_BYTES);
            try {
                $response = Http::withOptions([
                    'allow_redirects' => false,
                    'sink' => $sink,
                    'curl' => [CURLOPT_RESOLVE => [$pin], CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS],
                    'on_stats' => function ($stats) use (&$usedIp) {
                        $usedIp = $stats->getHandlerStats()['primary_ip'] ?? null;
                    },
                ])->withHeaders(['User-Agent' => 'Mozilla/5.0 (compatible; link-check)'])
                    ->timeout(self::TIMEOUT_SECONDS)->get($url);
            } catch (Throwable $e) {
                throw new \RuntimeException($sink->overflow ? 'the page is too big' : $e->getMessage(), 0, $e);
            }
            if ($usedIp === null || @inet_pton($usedIp) !== @inet_pton($ip)) {
                throw new \RuntimeException('the connection did not go to the checked address');
            }
            $location = $response->header('Location');
            if ($response->status() >= 300 && $response->status() < 400 && $location !== '') {
                $url = (string) UriResolver::resolve(new Uri($url), new Uri($location));

                continue;
            }
            $headers = array_change_key_case(array_map(fn ($v) => implode(', ', (array) $v), $response->headers()), CASE_LOWER);

            return [$response->status(), $headers, $sink->contents()];
        }
        throw new \RuntimeException('too many redirects');
    }

    /** An http(s) URL whose host resolves only to public addresses (no SSRF into the server's network). */
    public static function isPublicHttpUrl(string $url): bool
    {
        return self::publicAddress($url) !== null;
    }

    /**
     * One address to connect to for an http(s) URL, or null. EVERY A and AAAA record of the host
     * must be public (one private answer is enough to refuse), and the caller pins the connection
     * to the address returned (see fetch()).
     */
    public static function publicAddress(string $url, ?callable $resolve = null): ?string
    {
        if (UrlSafety::httpUrlOrNull($url) === null) {
            return null;
        }
        $host = strtolower(trim((string) parse_url($url, PHP_URL_HOST), '[]'));
        if ($host === '' || str_ends_with($host, '.')) {
            return null;  // a trailing dot would not match curl's pinned host key
        }
        $resolve ??= function (string $name): array {
            $records = @dns_get_record($name, DNS_A | DNS_AAAA);
            if ($records === false) {
                // The DNS query itself failed (seen on Windows): the system resolver's IPv4 answers.
                // Still safe: the connection is pinned to the address checked and verified after.
                return gethostbynamel($name) ?: [];
            }

            return array_values(array_filter(array_map(fn ($r) => $r['ip'] ?? $r['ipv6'] ?? null, $records)));
        };
        $ips = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : $resolve($host);
        if ($ips === []) {
            return null;
        }
        foreach ($ips as $ip) {
            if (! self::isPublicIp($ip)) {
                return null;
            }
        }

        return $ips[0];
    }

    /**
     * A public unicast address, judged on its bytes (never its spelling). An IPv6 address that
     * carries an IPv4 one (::ffff:0:0/96, ::ffff:0:0:0/96, ::/96, 64:ff9b::/96 NAT64, 2002::/16
     * 6to4) is judged by that IPv4 address; 64:ff9b:1::/48 is refused outright; so are
     * unique-local (fc00::/7) and link-local (fe80::/10) IPv6, and 0.0.0.0/8.
     */
    public static function isPublicIp(string $ip): bool
    {
        $bin = @inet_pton(trim($ip, '[]'));
        if ($bin === false) {
            return false;
        }
        if (strlen($bin) === 16) {
            $zero = fn (int $from, int $len) => substr($bin, $from, $len) === str_repeat("\0", $len);
            if ($zero(0, 10) && substr($bin, 10, 2) === "\xff\xff") {
                $bin = substr($bin, 12, 4);                                       // ::ffff:a.b.c.d
            } elseif ($zero(0, 8) && substr($bin, 8, 2) === "\xff\xff" && $zero(10, 2)) {
                $bin = substr($bin, 12, 4);                                       // ::ffff:0:a.b.c.d
            } elseif ($zero(0, 12)) {
                $bin = substr($bin, 12, 4);                                       // ::a.b.c.d, ::, ::1
            } elseif (substr($bin, 0, 4) === "\x00\x64\xff\x9b" && $zero(4, 8)) {
                $bin = substr($bin, 12, 4);                                       // 64:ff9b::/96
            } elseif (substr($bin, 0, 6) === "\x00\x64\xff\x9b\x00\x01") {
                return false;                                                     // 64:ff9b:1::/48
            } elseif (substr($bin, 0, 2) === "\x20\x02") {
                $bin = substr($bin, 2, 4);                                        // 2002::/16
            } else {
                $first = ord($bin[0]);
                if (($first & 0xFE) === 0xFC || ($first === 0xFE && (ord($bin[1]) & 0xC0) === 0x80)) {
                    return false;                                                 // fc00::/7, fe80::/10
                }

                return (bool) filter_var(inet_ntop($bin), FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
            }
        }
        $v4 = inet_ntop($bin);

        return ord($bin[0]) !== 0
            && (bool) filter_var($v4, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
    }
}
