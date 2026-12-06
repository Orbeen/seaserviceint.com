@extends('layouts.app')

@section('title', 'Dashboard')

@section('content')
<h1 class="mb-4 text-xl font-semibold">Dashboard</h1>

@if ($warnings)
    <ul class="mb-4 space-y-1 rounded border border-amber-200 bg-amber-50 px-3 py-2 text-sm text-amber-900" role="alert">
        @foreach ($warnings as $warning) <li>{{ $warning }}</li> @endforeach
    </ul>
@endif

<div class="mb-6 grid grid-cols-2 gap-3 lg:grid-cols-4">
    @foreach ([
        ['Active leads', $counts['active'], route('leads.index', ['status' => 'active'])],
        ['Sent today', $counts['sentToday'], null],
        ['Replies waiting', $counts['waitingReplies'], route('inbox')],
        ['Problems', $counts['problems'], null],
    ] as [$label, $value, $link])
        <div class="rounded-lg border border-slate-200 bg-white p-4">
            <p class="text-sm text-slate-500">{{ $label }}</p>
            <p @class(['text-2xl font-semibold', 'text-red-700' => $label === 'Problems' && $value > 0])>
                @if ($link) <a href="{{ $link }}" class="hover:underline">{{ $value }}</a> @else {{ $value }} @endif
            </p>
        </div>
    @endforeach
</div>

<section class="rounded-lg border border-slate-200 bg-white">
    <h2 class="border-b border-slate-200 px-4 py-3 font-medium">Emails that need you</h2>
    <ul class="divide-y divide-slate-100 text-sm">
    @forelse ($problems as $m)
        <li class="flex flex-col gap-1 px-4 py-3 sm:flex-row sm:items-center sm:gap-4">
            <span class="w-56 shrink-0">{{ $m->lead->email }} · Email {{ $m->step }}</span>
            <span class="flex-1 text-slate-600">
                <span class="font-medium {{ $m->status->value === 'unknown' ? 'text-amber-700' : 'text-red-700' }}">{{ $m->status->value === 'unknown' ? 'May have been sent' : 'Not sent' }}:</span>
                {{ $m->error }}
            </span>
            @include('partials.problem-actions', ['m' => $m])
        </li>
    @empty
        <li class="px-4 py-6 text-center text-slate-500">Nothing needs you right now.</li>
    @endforelse
    </ul>
</section>

@php($rate = fn (array $row) => $row['emailed'] > 0 ? round($row['replied'] / $row['emailed'] * 100).'%' : '–')
@php($card = 'mt-6 overflow-x-auto rounded-lg border border-slate-200 bg-white')
@php($th = 'px-4 py-2 text-left font-medium text-slate-500')

<section class="{{ $card }}" aria-labelledby="report_h">
    <h2 id="report_h" class="border-b border-slate-200 px-4 py-3 font-medium">Report
        @foreach ($limits as $l)
            <span class="ml-2 text-sm font-normal text-slate-500">{{ $l['label'] }} today: {{ $l['sent'] }}/{{ $l['limit'] }} sequence emails sent</span>
        @endforeach
    </h2>
    <table class="w-full text-sm">
        <thead><tr><th scope="col" class="{{ $th }}"><span class="sr-only">Number</span></th>@foreach ($periods as $label => $p)<th scope="col" class="{{ $th }}">{{ $label }}</th>@endforeach</tr></thead>
        <tbody class="divide-y divide-slate-100">
            @foreach (['sequence' => 'Sequence emails sent', 'custom' => 'Custom emails and answers sent', 'replies' => 'Replies (automatic ones left out)', 'rate' => 'Reply rate', 'bounced' => 'Bounced addresses', 'unsubscribed' => 'Unsubscribed addresses'] as $key => $label)
                <tr>
                    <th scope="row" class="px-4 py-2 text-left font-normal">{{ $label }}</th>
                    @foreach ($periods as $p)<td class="px-4 py-2 font-medium">{{ $key === 'rate' ? $rate($p) : $p[$key] }}</td>@endforeach
                </tr>
            @endforeach
        </tbody>
    </table>
    <p class="border-t border-slate-100 px-4 py-2 text-xs text-slate-500">Reply rate = addresses that replied ÷ addresses that were emailed, in the same period.</p>
</section>

<section class="{{ $card }}" aria-labelledby="pipeline_h">
    <h2 id="pipeline_h" class="border-b border-slate-200 px-4 py-3 font-medium">Sequences</h2>
    <dl class="grid grid-cols-2 gap-3 p-4 text-sm sm:grid-cols-4 lg:grid-cols-7">
        @foreach (['active' => 'Running', 'finished' => 'Finished (all 3 sent)', 'replied' => 'Replied', 'eta_passed' => 'Stopped: ETA passed', 'stopped' => 'Stopped by you', 'bounced' => 'Bounced', 'unsubscribed' => 'Unsubscribed'] as $status => $label)
            <div><dt class="text-slate-500">{{ $label }}</dt><dd class="text-xl font-semibold"><a href="{{ route('leads.index', ['status' => $status]) }}" class="hover:underline">{{ $pipeline[$status] ?? 0 }}</a></dd></div>
        @endforeach
    </dl>
</section>

<section class="{{ $card }}" aria-labelledby="phase_h">
    <h2 id="phase_h" class="border-b border-slate-200 px-4 py-3 font-medium">By phase (all time)</h2>
    <table class="w-full text-sm">
        <thead><tr>@foreach (['Phase', 'Running leads', 'Sent', 'Replies', 'Reply rate'] as $h)<th scope="col" class="{{ $th }}">{{ $h }}</th>@endforeach</tr></thead>
        <tbody class="divide-y divide-slate-100">
            @foreach (\App\Models\Lead::PHASES as $n => $label)
                @php($v = $phases[$n] ?? ['sequence' => 0, 'custom' => 0, 'replies' => 0, 'emailed' => 0, 'replied' => 0])
                <tr><th scope="row" class="px-4 py-2 text-left font-normal"><a href="{{ route('leads.index', ['phase' => $n]) }}" class="hover:underline">{{ $label }}</a></th><td class="px-4 py-2">{{ $running[$n] ?? 0 }}</td><td class="px-4 py-2">{{ $v['sequence'] + $v['custom'] }}</td><td class="px-4 py-2">{{ $v['replies'] }}</td><td class="px-4 py-2 font-medium">{{ $rate($v) }}</td></tr>
            @endforeach
        </tbody>
    </table>
</section>

<div class="grid gap-x-6 lg:grid-cols-2">
    <section class="{{ $card }}" aria-labelledby="dept_h">
        <h2 id="dept_h" class="border-b border-slate-200 px-4 py-3 font-medium">By department (all time)</h2>
        <table class="w-full text-sm">
            <thead><tr>@foreach (['Department', 'Sent', 'Replies', 'Reply rate'] as $h)<th scope="col" class="{{ $th }}">{{ $h }}</th>@endforeach</tr></thead>
            <tbody class="divide-y divide-slate-100">
                @forelse ($departments as $d)
                    <tr><th scope="row" class="px-4 py-2 text-left font-normal">{{ $d['name'] }}</th><td class="px-4 py-2">{{ $d['sequence'] + $d['custom'] }}</td><td class="px-4 py-2">{{ $d['replies'] }}</td><td class="px-4 py-2 font-medium">{{ $rate($d) }}</td></tr>
                @empty
                    <tr><td colspan="4" class="px-4 py-6 text-center text-slate-500">No emails sent yet.</td></tr>
                @endforelse
            </tbody>
        </table>
    </section>

    <section class="{{ $card }}" aria-labelledby="visit_h">
        <h2 id="visit_h" class="border-b border-slate-200 px-4 py-3 font-medium">By vessel visit (all time)</h2>
        <table class="w-full text-sm">
            <thead><tr>@foreach (['Visit', 'Sent', 'Replies', 'Reply rate'] as $h)<th scope="col" class="{{ $th }}">{{ $h }}</th>@endforeach</tr></thead>
            <tbody class="divide-y divide-slate-100">
                @foreach ([1 => 'First time', 2 => '2nd time or later'] as $n => $label)
                    @php($v = $visits[$n] ?? ['sequence' => 0, 'custom' => 0, 'replies' => 0, 'emailed' => 0, 'replied' => 0])
                    <tr><th scope="row" class="px-4 py-2 text-left font-normal">{{ $label }}</th><td class="px-4 py-2">{{ $v['sequence'] + $v['custom'] }}</td><td class="px-4 py-2">{{ $v['replies'] }}</td><td class="px-4 py-2 font-medium">{{ $rate($v) }}</td></tr>
                @endforeach
            </tbody>
        </table>
    </section>
</div>

<section class="{{ $card }}" aria-labelledby="chart_h">
    <h2 id="chart_h" class="border-b border-slate-200 px-4 py-3 font-medium">Last 30 days
        <span class="ml-2 text-sm font-normal text-slate-500"><span class="inline-block size-2.5 bg-sky-600"></span> sent <span class="ml-2 inline-block size-2.5 bg-emerald-500"></span> replies</span>
    </h2>
    @php($top = max(1, $chart->max('sent'), $chart->max('replies')))
    <ol class="flex h-40 min-w-[36rem] items-end gap-1 px-4 pt-4">
        @foreach ($chart as $c)
            <li class="flex h-full flex-1 items-end gap-px" title="{{ $c['day']->format('j M') }}: {{ $c['sent'] }} sent, {{ $c['replies'] }} replies">
                <span class="sr-only">{{ $c['day']->format('j M') }}: {{ $c['sent'] }} sent, {{ $c['replies'] }} replies</span>
                <span class="flex-1 bg-sky-600" style="height: {{ $c['sent'] / $top * 100 }}%"></span>
                <span class="flex-1 bg-emerald-500" style="height: {{ $c['replies'] / $top * 100 }}%"></span>
            </li>
        @endforeach
    </ol>
    <p class="flex min-w-[36rem] justify-between px-4 py-2 text-xs text-slate-500"><span>{{ $chart->first()['day']->format('j M') }}</span><span>Highest day: {{ $top === 1 && $chart->max('sent') < 1 ? 0 : $top }}</span><span>{{ $chart->last()['day']->format('j M') }}</span></p>
</section>

<section class="{{ $card }}" aria-labelledby="upcoming_h">
    <h2 id="upcoming_h" class="border-b border-slate-200 px-4 py-3 font-medium">Vessels arriving in the next 7 days with no reply yet</h2>
    <ul class="divide-y divide-slate-100 text-sm">
        @forelse ($upcoming as $call)
            <li class="flex flex-wrap items-center gap-x-4 px-4 py-2">
                <a href="{{ route('leads.index', ['q' => $call->vessel]) }}" class="w-64 font-medium text-sky-700 underline">{{ $call->vessel }}</a>
                <span>ETA {{ $call->eta->format('j M, H:i') }}</span>
                <span class="text-slate-500">{{ $call->company }}</span>
                <span class="text-slate-500">{{ $call->leads_count }} {{ Str::plural('contact', $call->leads_count) }}</span>
            </li>
        @empty
            <li class="px-4 py-6 text-center text-slate-500">No vessel is waiting for a reply this week.</li>
        @endforelse
    </ul>
</section>
@endsection
