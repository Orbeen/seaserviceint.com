<?php

namespace App\Support;

class UrlSafety
{
    /**
     * A stored contact/social URL is rendered straight into an href — a
     * value like "javascript:alert(1)" would execute on click. Only
     * http(s) URLs are safe to link out to; anything else (including
     * malformed values) is rejected so the view can fall back to plain
     * text instead of an anchor.
     */
    public static function httpUrlOrNull(?string $value): ?string
    {
        $value = trim((string) $value);
        if ($value === '') {
            return null;
        }

        if (! preg_match('/^https?:\/\//i', $value)) {
            return null;
        }

        return filter_var($value, FILTER_VALIDATE_URL) ? $value : null;
    }
}
