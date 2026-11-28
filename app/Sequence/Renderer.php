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
    /** @return array{subject: string, body: string} */
    public function render(SequenceStep $step, Lead $lead, ?string $firstSubject): array
    {
        $department = (string) $lead->department?->name;
        // The greeting pair, so "Dear {{company}} {{department}} team," never shows a stand-in or a double space.
        $team = trim($lead->company.' '.$department);
        $values = [
            ' {{company}} {{department}}' => $team === '' ? '' : ' '.$team,
            '{{name}}' => filled($lead->name) ? $lead->name : 'there',
            '{{company}}' => filled($lead->company) ? $lead->company : 'your company',
            '{{department}}' => $department,
        ];

        $subject = $step->position === 1
            ? strtr((string) $step->subject, $values)
            : 'Re: '.$firstSubject;

        $body = rtrim(strtr((string) $step->body, $values))
            ."\n\n--\nTo stop these emails: ".route('unsubscribe', $lead->unsubscribe_token);

        return ['subject' => $subject, 'body' => $body];
    }
}
