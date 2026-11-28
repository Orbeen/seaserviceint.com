<?php

namespace App\Http\Controllers;

use App\Enums\LeadStatus;
use App\Enums\MessageStatus;
use App\Models\Lead;
use App\Models\Mailbox;
use App\Models\Message;
use Illuminate\View\View;

class DashboardController extends Controller
{
    private const SYNC_WARNING_MINUTES = 30;

    public function __invoke(): View
    {
        $problemStatuses = [MessageStatus::Failed->value, MessageStatus::Unknown->value];

        $counts = [
            'active' => Lead::where('status', LeadStatus::Active->value)->count(),
            'sentToday' => Message::where('direction', 'out')->where('status', MessageStatus::Sent->value)->where('sent_at', '>=', today())->count(),
            'waitingReplies' => Message::where('direction', 'in')->where('is_auto', false)->whereNull('read_at')->count(),
            // Sequence emails only, like the list below: those are the ones with Retry / Mark as sent.
            'problems' => Message::where('direction', 'out')->whereNotNull('step')->whereIn('status', $problemStatuses)->count(),
        ];

        $warnings = [];
        foreach (Mailbox::orderBy('key')->get() as $mailbox) {
            if (! $mailbox->isConnected()) {
                $warnings[] = "{$mailbox->label()} is not connected.";

                continue;
            }
            if ($mailbox->last_error) {
                $warnings[] = "{$mailbox->label()}: {$mailbox->last_error}";
            }
            if ($mailbox->last_synced_at === null) {
                $warnings[] = "{$mailbox->label()} has not been checked for replies yet. Is the cron job running?";
            } elseif ($mailbox->last_synced_at->lt(now()->subMinutes(self::SYNC_WARNING_MINUTES))) {
                $warnings[] = "{$mailbox->label()} has not been checked for replies for ".(int) $mailbox->last_synced_at->diffInMinutes(now()).' minutes. Is the cron job running?';
            }
        }

        $problems = Message::with('lead')
            ->where('direction', 'out')->whereNotNull('step')->whereIn('status', $problemStatuses)
            ->latest('updated_at')->limit(20)->get();

        return view('dashboard', compact('counts', 'warnings', 'problems'));
    }
}
