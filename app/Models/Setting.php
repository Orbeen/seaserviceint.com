<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** The Analyzer's two editable lists. */
class Setting extends Model
{
    protected $primaryKey = 'key';

    protected $keyType = 'string';

    public $incrementing = false;

    public $timestamps = false;

    protected $guarded = [];

    private const DEFAULTS = [
        // Email finder: the part before the @, most useful first (only the first 15 are tried).
        'finder_names' => "info\noffice\nops\noperations\nchartering\ntechnical\ncrewing\npurchasing\nprocurement\naccounts\ncommercial\nfleet\nmarine\nhr\nadmin\ncrew\nmanning\nrecruitment\npurchase\nsupply\nqhse\nsafety\ndpa\nagency\nshipping\nsales\nfinance\nmanagement\ncontact\nenquiry",
        'relevance_words' => "shipping\nvessel\nmaritime\nmarine\nchartering\nship management",
        'blocked_domains' => "facebook.com\nlinkedin.com\nyoutube.com\ninstagram.com\ntwitter.com\nx.com\ntiktok.com\npinterest.com\nreddit.com\nwikipedia.org\ngoogle.com\namazon.com\nindeed.com\nyelp.com\nseaserviceint.com\nseaservint.com",
    ];

    public static function text(string $key): string
    {
        $row = self::find($key);

        return $row ? (string) $row->value : (self::DEFAULTS[$key] ?? '');
    }

    /** Websites the checker sends to the analyzer each minute. */
    public static function batchSize(): int
    {
        return max(1, min(50, (int) (self::find('checker_batch')?->value ?: 5)));
    }

    /** @return list<string> one per line, lowercased, no blanks */
    public static function lines(string $key): array
    {
        return array_values(array_unique(array_filter(array_map(fn ($l) => mb_strtolower(trim($l)), preg_split('/[\r\n]+/', self::text($key))))));
    }
}
