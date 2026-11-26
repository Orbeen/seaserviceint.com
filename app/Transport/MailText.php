<?php

namespace App\Transport;

/** Plain text from an HTML-only email, for showing on the Replies page. */
class MailText
{
    public static function fromHtml(string $html): string
    {
        $text = preg_replace('#<(script|style|head)\b[^>]*>.*?</\1\s*>#is', '', $html) ?? '';
        $text = preg_replace('#<br\s*/?>|</(p|div|li|tr|h[1-6]|blockquote)\s*>#i', "\n", $text) ?? '';
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim(preg_replace("/\n{3,}/", "\n\n", $text) ?? '');
    }
}
