<?php

namespace App\Enums;

enum LeadStatus: string
{
    case Active = 'active';
    case Replied = 'replied';
    case Finished = 'finished';
    case Bounced = 'bounced';
    case Unsubscribed = 'unsubscribed';
    case Stopped = 'stopped';

    public function label(): string
    {
        return ucfirst($this->value);
    }
}
