<?php

namespace App\Sequence;

use App\Models\Lead;
use App\Models\SequenceStep;

/**
 * Turns a template into the subject and body for one lead. One strtr pass, so
 * a name like "{{company}}" prints literally instead of being substituted again.
 */
class Renderer
{
    /** @return array{subject: string, body: string} */
    public function render(SequenceStep $step, Lead $lead, ?string $firstSubject): array
    {
        $values = [
            '{{name}}' => filled($lead->name) ? $lead->name : 'there',
            '{{company}}' => filled($lead->company) ? $lead->company : 'your company',
        ];

        $subject = $step->position === 1
            ? strtr((string) $step->subject, $values)
            : 'Re: '.$firstSubject;

        $body = rtrim(strtr((string) $step->body, $values))
            ."\n\n--\nTo stop these emails: ".route('unsubscribe', $lead->unsubscribe_token);

        return ['subject' => $subject, 'body' => $body];
    }
}
