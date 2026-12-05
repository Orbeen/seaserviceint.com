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
    case Manual = 'manual'; // a custom email to an address that is not in the list; hidden on Leads, has no sequence
    case EtaPassed = 'eta_passed'; // the vessel's ETA day is over: nothing more is sent
    case NoEmail = 'no_email'; // a contact with only a phone number

    public function label(): string
    {
        return $this === self::EtaPassed ? 'ETA passed' : ucfirst(str_replace('_', ' ', $this->value));
    }
}
