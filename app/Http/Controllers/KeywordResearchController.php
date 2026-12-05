<?php

namespace App\Http\Controllers;

use App\Models\Keyword;
use App\Support\SafeFetch;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Keyword Research: seed keywords -> many keywords. Nothing is stored here; the endpoints only
 * fetch public pages for a signed-in user. The list is queued by KeywordController::store.
 */
class KeywordResearchController extends Controller
{
    /** Amazon autocomplete host + marketplace id, for the countries it was checked with. */
    private const AMAZON = [
        'us' => ['completion.amazon.com', 'ATVPDKIKX0DER'],
        'gb' => ['completion.amazon.co.uk', 'A1F83G8C2ARO7P'],
        'ca' => ['completion.amazon.ca', 'A2EUQ1WTGCTBG2'],
    ];

    public function index()
    {
        return view('keywords.research');
    }

    /** One autocomplete request. The page calls it once per step, about one a second. */
    public function suggest(Request $request)
    {
        $d = $request->validate([
            'source' => 'required|in:google,youtube,trends,amazon,wikipedia',
            'term' => 'required|string|max:100',
            'hl' => 'required|alpha|size:2',
            'gl' => 'required|alpha|size:2',
        ]);
        [$hl, $gl, $term] = [strtolower($d['hl']), strtolower($d['gl']), $d['term']];

        try {
            $google = fn (array $extra = []) => Http::timeout(12)->get('https://suggestqueries.google.com/complete/search',
                ['client' => 'firefox', 'ie' => 'utf-8', 'oe' => 'utf-8', 'hl' => $hl, 'gl' => $gl, 'q' => $term] + $extra)->throw()->json(1);

            $phrases = match ($d['source']) {
                'google' => $google(),
                'youtube' => $google(['ds' => 'yt']),
                // Wikipedia answers 403 to a request without a User-Agent.
                'wikipedia' => Http::timeout(12)->withUserAgent('KeywordResearch/1.0')->get("https://{$hl}.wikipedia.org/w/api.php",
                    ['action' => 'opensearch', 'limit' => 10, 'format' => 'json', 'search' => $term])->throw()->json(1),
                // Trends answers with an anti-JSON-hijacking prefix before the JSON.
                'trends' => array_column(json_decode(preg_replace('/^\)\]\}\',?\s*/', '', Http::timeout(12)
                    ->get('https://trends.google.com/trends/api/autocomplete/'.rawurlencode($term), ['hl' => $hl])->throw()->body()), true)['default']['topics'] ?? [], 'title'),
                'amazon' => isset(self::AMAZON[$gl]) ? array_column(Http::timeout(12)->get('https://'.self::AMAZON[$gl][0].'/api/2017/suggestions',
                    ['mid' => self::AMAZON[$gl][1], 'alias' => 'aps', 'prefix' => $term])->throw()->json('suggestions') ?? [], 'value') : [],
            };
        } catch (Throwable $e) {
            return response()->json(['error' => mb_substr($e->getMessage(), 0, 150)], 502);
        }

        return response()->json(['phrases' => array_values(array_filter((array) $phrases, 'is_string'))]);
    }

    /**
     * Keywords one site shows: the title and h1-h3 of the page given, plus the article slugs in
     * its sitemap. SafeFetch::fetch refuses private/loopback addresses and caps the size.
     */
    public function site(Request $request)
    {
        $site = trim($request->validate(['site' => 'required|string|max:300'])['site']);
        $url = preg_match('/^https?:\/\//i', $site) ? $site : 'https://'.$site;
        $origin = parse_url($url, PHP_URL_SCHEME).'://'.parse_url($url, PHP_URL_HOST);
        $found = [];
        $notes = [];
        // One site gets 25 seconds in all; a fetch already started may still take its own 15.
        $until = microtime(true) + 25;
        $get = function (string $u) use ($until): string {
            if (microtime(true) > $until) {
                throw new \RuntimeException('time limit');
            }
            [$status, , $body] = SafeFetch::fetch($u);
            if ($status !== 200) {
                throw new \RuntimeException('HTTP '.$status);
            }

            return $body;
        };
        $clean = fn (string $s) => trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($s), ENT_QUOTES | ENT_HTML5, 'UTF-8')));

        try {
            preg_match_all('/<(title|h[1-3])[^>]*>(.*?)<\/\1>/is', $get($url), $m);
            foreach ($m[2] as $heading) {
                // "Article title | Site name" → the title part only.
                $found[] = ['phrase' => preg_split('/\s[|–—-]\s/u', $clean($heading))[0], 'url' => $url];
            }
        } catch (Throwable $e) {
            $notes[] = 'page: '.mb_substr($e->getMessage(), 0, 80);
        }

        try {
            $locs = function (string $xml): array {
                preg_match_all('/<loc>\s*(?:<!\[CDATA\[)?([^<\]]+)/', $xml, $l);

                return array_map('trim', $l[1]);
            };
            $xml = $get($origin.'/sitemap.xml');
            $pages = $locs($xml);
            if (stripos($xml, '<sitemapindex') !== false) {
                // The whole site (3 Dec 2026): every part of the sitemap, the post/blog parts first.
                // shortcut: at most 10 parts, 3,000 addresses and the 25 seconds above per site, so one huge
                // site cannot hold the request; raise the numbers if big sites come back thin.
                $children = $pages;
                usort($children, fn ($a, $b) => preg_match('/post|blog|article/i', $b) <=> preg_match('/post|blog|article/i', $a));
                $pages = [];
                foreach (array_slice($children, 0, 10) as $child) {
                    if (count($pages) >= 3000) {
                        break;
                    }
                    try {
                        $pages = array_merge($pages, $locs($get($child)));
                    } catch (Throwable $e) {
                        // one unreadable part: the other parts still count
                    }
                }
            }
            foreach (array_slice($pages, 0, 3000) as $loc) {
                $path = array_values(array_filter(explode('/', (string) parse_url($loc, PHP_URL_PATH))));
                $slug = preg_replace('/\.\w+$/', '', rawurldecode((string) end($path)));
                if (str_contains($slug, '-')) {
                    $found[] = ['phrase' => trim(preg_replace('/-+/', ' ', $slug)), 'url' => $loc];
                }
            }
        } catch (Throwable $e) {
            $notes[] = 'sitemap: '.mb_substr($e->getMessage(), 0, 80);
        }

        // Invalid UTF-8 from a badly encoded page would make the JSON response fail.
        $found = array_values(array_filter(array_map(fn ($f) => ['phrase' => mb_scrub(mb_substr($f['phrase'], 0, 120)), 'url' => mb_scrub($f['url'])], $found), fn ($f) => $f['phrase'] !== ''));

        return response()->json(['found' => $found, 'notes' => $notes]);
    }

    /** Which of these keywords are already in the Keywords list. */
    public function known(Request $request)
    {
        $d = $request->validate(['keywords' => 'required|array|max:20000', 'keywords.*' => 'string|max:255']);
        $have = [];
        foreach (array_chunk(array_map([Keyword::class, 'clean'], $d['keywords']), 500) as $chunk) {
            $have += Keyword::whereIn('keyword', $chunk)->pluck('keyword')->flip()->all();
        }

        return response()->json(['known' => array_values(array_filter($d['keywords'], fn ($k) => isset($have[Keyword::clean($k)])))]);
    }

    /**
     * Country / state / city lists for Local search, from the free countriesnow.space service
     * (only the country and state names are sent). Cached: the lists do not change.
     */
    public function geo(Request $request)
    {
        $d = $request->validate([
            'path' => 'required|in:iso,states,state/cities',
            'country' => 'nullable|string|max:60',
            'state' => 'nullable|string|max:60',
        ]);
        $key = 'kwresearch.geo.'.md5(json_encode([$d['path'], $d['country'] ?? '', $d['state'] ?? '']));

        try {
            $data = Cache::remember($key, now()->addDays(30), function () use ($d) {
                $base = 'https://countriesnow.space/api/v0.1/countries/'.$d['path'];
                $res = $d['path'] === 'iso' ? Http::timeout(15)->get($base)
                    : Http::timeout(15)->post($base, ['country' => $d['country'] ?? '', 'state' => $d['state'] ?? '']);

                return $res->throw()->json('data');
            });
        } catch (Throwable $e) {
            return response()->json(['error' => 'The location list could not be loaded.'], 502);
        }

        return response()->json(['data' => $data]);
    }
}
