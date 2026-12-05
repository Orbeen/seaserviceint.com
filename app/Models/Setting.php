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
        'relevance_words' => "shipping\nvessel\nmaritime\nmarine\nchartering\nship management",
        'blocked_domains' => "facebook.com\nlinkedin.com\nyoutube.com\ninstagram.com\ntwitter.com\nx.com\ntiktok.com\npinterest.com\nreddit.com\nwikipedia.org\ngoogle.com\namazon.com\nindeed.com\nyelp.com\nseaserviceint.com\nseaservint.com",
    ];

    public static function text(string $key): string
    {
        $row = self::find($key);

        return $row ? (string) $row->value : (self::DEFAULTS[$key] ?? '');
    }

    /** @return list<string> one per line, lowercased, no blanks */
    public static function lines(string $key): array
    {
        return array_values(array_unique(array_filter(array_map(fn ($l) => mb_strtolower(trim($l)), preg_split('/[\r\n]+/', self::text($key))))));
    }
}
