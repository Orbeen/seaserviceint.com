<?php

namespace App\Http\Controllers;

use App\Enums\LeadStatus;
use App\Enums\MessageStatus;
use App\Models\Department;
use App\Models\Lead;
use App\Models\Mailbox;
use App\Models\Message;
use App\Models\VesselCall;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\View\View;

class DashboardController extends Controller
{
    private const SYNC_WARNING_MINUTES = 30;

    private const BOUNCE_WARNING_PERCENT = 5;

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

        $mailboxes = Mailbox::orderBy('key')->get();
        $warnings = [];
        foreach ($mailboxes as $mailbox) {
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

        // The report: the same numbers for today, 7 days, 30 days and all time.
        $periods = [];
        foreach (['Today' => today(), '7 days' => today()->subDays(6), '30 days' => today()->subDays(29), 'All time' => null] as $label => $from) {
            // shortcut: a lead has no "bounced at" time, so its last change stands in for it; add a column if these numbers must be exact.
            $halted = fn (LeadStatus $s) => Lead::where('status', $s->value)->when($from, fn ($q) => $q->where('updated_at', '>=', $from))->distinct()->count('email');
            $periods[$label] = $this->stats($from)->first() + ['bounced' => $halted(LeadStatus::Bounced), 'unsubscribed' => $halted(LeadStatus::Unsubscribed)];
        }
        $month = $periods['30 days'];
        if ($month['emailed'] > 0 && $month['bounced'] / $month['emailed'] * 100 > self::BOUNCE_WARNING_PERCENT) {
            $warnings[] = "Bounce rate is high: {$month['bounced']} of {$month['emailed']} addresses bounced in the last 30 days. Check the address list before sending more.";
        }

        $names = Department::pluck('name', 'id');
        $days = $this->stats(today()->subDays(29), 'date(coalesce(messages.sent_at, messages.received_at))')->keyBy('grp');

        return view('dashboard', compact('counts', 'warnings', 'problems', 'periods') + [
            'limits' => $mailboxes->filter->isConnected()->map(fn (Mailbox $m) => [
                'label' => $m->label(), 'limit' => $m->daily_limit,
                'sent' => Message::where('mailbox_id', $m->id)->where('direction', 'out')->whereNotNull('step')
                    ->where('status', MessageStatus::Sent->value)->where('sent_at', '>=', today())->count(),
            ])->values(),
            'pipeline' => Lead::toBase()->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status'),
            'phases' => $this->stats(null, 'leads.phase')->keyBy('grp'),
            'running' => Lead::toBase()->where('status', LeadStatus::Active->value)->selectRaw('phase, count(*) as n')->groupBy('phase')->pluck('n', 'phase'),
            'departments' => $this->stats(null, 'leads.department_id')
                ->map(fn ($row) => ['name' => $row['grp'] === null ? 'General' : ($names[$row['grp']] ?? 'Deleted department')] + $row)->sortBy('name')->values(),
            'visits' => $this->stats(null, 'case when exists (select 1 from vessel_calls earlier where earlier.vessel_key = vessel_calls.vessel_key and earlier.eta < vessel_calls.eta) then 2 else 1 end', calls: true)->keyBy('grp'),
            'chart' => collect(range(29, 0))->map(fn (int $ago) => today()->subDays($ago))
                ->map(fn ($day) => ['day' => $day, 'sent' => ($days[$day->toDateString()]['sequence'] ?? 0) + ($days[$day->toDateString()]['custom'] ?? 0), 'replies' => $days[$day->toDateString()]['replies'] ?? 0]),
            'upcoming' => VesselCall::whereBetween('eta', [today(), today()->addDays(7)->endOfDay()])
                ->whereDoesntHave('leads', fn ($q) => $q->where('status', LeadStatus::Replied->value))
                ->withCount('leads')->orderBy('eta')->limit(50)->get(),
        ]);
    }

    /**
     * Sent emails (sequence and custom), real replies, and how many addresses were emailed and replied,
     * optionally since a day and per group. The reply rate is replied / emailed addresses.
     */
    private function stats(?CarbonInterface $from = null, ?string $group = null, bool $calls = false): Collection
    {
        $sent = "messages.direction = 'out' and messages.status = 'sent'";
        $reply = "messages.direction = 'in' and messages.is_auto = 0";

        return Message::query()->join('leads', 'leads.id', '=', 'messages.lead_id')
            ->when($calls, fn ($q) => $q->join('vessel_calls', 'vessel_calls.id', '=', 'leads.vessel_call_id'))
            ->when($from, fn ($q) => $q->whereRaw('coalesce(messages.sent_at, messages.received_at) >= ?', [$from]))
            ->when($group, fn ($q) => $q->selectRaw("{$group} as grp")->groupBy('grp'))
            ->selectRaw("sum(case when {$sent} and messages.step is not null then 1 else 0 end) as sequence")
            ->selectRaw("sum(case when {$sent} and messages.step is null then 1 else 0 end) as custom")
            ->selectRaw("sum(case when {$reply} then 1 else 0 end) as replies")
            ->selectRaw("count(distinct case when {$sent} then leads.email end) as emailed")
            ->selectRaw("count(distinct case when {$reply} then leads.email end) as replied")
            ->toBase()->get()
            ->map(fn ($row) => ['grp' => $row->grp ?? null] + array_map('intval', array_diff_key((array) $row, ['grp' => 0])));
    }
}
