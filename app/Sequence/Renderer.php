<?php

namespace App\Sequence;

use App\Models\Lead;
use App\Models\SequenceStep;

/**
 * Turns a template into the subject and body for one lead. One strtr pass, so
 * a name like "{{company}}" prints literally instead of being substituted again
 * (strtr also tries the longest key first, which the greeting pair relies on).
 */
class Renderer
{
    /**
     * Ends every first-contact email. The unsubscribe link itself goes in the List-Unsubscribe
     * header (mail apps show their own button); a "STOP" reply unsubscribes (ReplyProcessor).
     */
    public const FOOTER = "\n\n--\nIf you would prefer not to receive further emails from us, simply reply \"STOP\".";

    /** @return array{subject: string, body: string} */
    public function render(SequenceStep $step, Lead $lead, ?string $firstSubject): array
    {
        $department = (string) $lead->department?->name;
        // The greeting pair, so "Dear {{company}} {{department}} team," never shows a stand-in or a double space.
        $team = trim($lead->company.' '.$department);
        $raw = ['{{name}}' => (string) $lead->name, '{{company}}' => (string) $lead->company, '{{department}}' => $department, '{{vessel}}' => (string) $lead->vessel];
        $values = [
            ' {{company}} {{department}}' => $team === '' ? '' : ' '.$team,
            '{{name}}' => filled($lead->name) ? $lead->name : 'there',
            '{{company}}' => filled($lead->company) ? $lead->company : 'your company',
            '{{department}}' => $department,
            '{{vessel}}' => (string) $lead->vessel,
            '{{recipient}}' => filled($lead->name) ? $lead->name : trim($team.' team'),
        ];
        $fill = fn (string $template) => strtr(self::optional($template, $raw), $values);

        $subject = $step->position === 1
            ? $fill((string) $step->subject)
            : 'Re: '.$firstSubject;

        $body = rtrim($fill((string) $step->body))
            .self::FOOTER;

        return ['subject' => $subject, 'body' => $body];
    }

    /** "[[{{vessel}}, ]]" keeps its inside only when every placeholder in it has a value; brackets without a placeholder stay as typed. */
    private static function optional(string $template, array $raw): string
    {
        return preg_replace_callback('/\[\[(.*?)\]\]/s', function (array $m) use ($raw) {
            preg_match_all('/\{\{\w+\}\}/', $m[1], $found);
            if ($found[0] === []) {
                return $m[0];
            }
            foreach ($found[0] as $placeholder) {
                if (array_key_exists($placeholder, $raw) && trim($raw[$placeholder]) === '') {
                    return '';
                }
            }

            return $m[1];
        }, $template);
    }
}
