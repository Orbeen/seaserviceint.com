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
    case Manual = 'manual'; // made by the New email page; has no sequence

    public function label(): string
    {
        return ucfirst($this->value);
    }
}
