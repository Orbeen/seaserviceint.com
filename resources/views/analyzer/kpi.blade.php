@extends('layouts.app')

@section('title', 'Analyzer KPI')

@section('content')
<div class="mb-4 flex flex-wrap items-center justify-between gap-3">
    <h1 class="text-xl font-semibold">Analyzer KPI</h1>
    <a href="{{ route('analyzer.index') }}" class="text-sm text-sky-700 underline">Analyzer</a>
</div>

<nav class="mb-3 flex gap-1 border-b border-slate-200 text-sm" aria-label="Period">
    @foreach (['day' => 'Day', 'month' => 'Month', 'total' => 'Date range'] as $key => $label)
        <a href="{{ route('analyzer.kpi', ['view' => $key]) }}" @if ($view === $key) aria-current="page" @endif
           class="border-b-2 px-3 py-2 {{ $view === $key ? 'border-sky-700 font-medium text-sky-700' : 'border-transparent text-slate-600' }}">{{ $label }}</a>
    @endforeach
</nav>

<form method="GET" class="mb-4 flex flex-wrap items-end gap-3 text-sm">
    <input type="hidden" name="view" value="{{ $view }}">
    @if ($view === 'day')
        <label class="block">Day<input type="date" name="day" value="{{ $from->format('Y-m-d') }}" class="mt-1 block rounded border border-slate-300 px-2 py-1.5"></label>
    @elseif ($view === 'month')
        <label class="block">Month<input type="month" name="month" value="{{ $from->format('Y-m') }}" class="mt-1 block rounded border border-slate-300 px-2 py-1.5"></label>
    @else
        <label class="block">From<input type="date" name="from" value="{{ $from->format('Y-m-d') }}" class="mt-1 block rounded border border-slate-300 px-2 py-1.5"></label>
        <label class="block">To<input type="date" name="to" value="{{ $to->format('Y-m-d') }}" class="mt-1 block rounded border border-slate-300 px-2 py-1.5"></label>
    @endif
    <button class="rounded bg-slate-800 px-3 py-1.5 font-medium text-white hover:bg-slate-700">Show</button>
</form>

<p class="mb-3 text-xs text-slate-500">
    <b>Found</b>: websites added to Analyzer in this period, by the person who pressed Search or pasted them. <b>Checked</b>: websites the checker finished in this period.
    The status columns show where the websites found in this period stand now.
</p>

<div class="overflow-x-auto rounded-lg border border-slate-200 bg-white">
    <table class="w-full text-left text-sm">
        <thead class="text-slate-500"><tr>
            <th class="px-3 py-2">Person</th><th class="px-3 py-2">Found</th><th class="px-3 py-2">Checked</th>
            @foreach (\App\Models\Site::STATUSES as $label)<th class="px-3 py-2">{{ $label }}</th>@endforeach
        </tr></thead>
        <tbody>
        @forelse ($rows as $row)
            <tr class="border-t border-slate-100">
                <td class="px-3 py-2">{{ $row['name'] }}</td><td class="px-3 py-2 font-medium">{{ $row['found'] }}</td><td class="px-3 py-2">{{ $row['checked'] }}</td>
                @foreach (\App\Models\Site::STATUSES as $key => $label)<td class="px-3 py-2">{{ $row['statuses'][$key] ?? '—' }}</td>@endforeach
            </tr>
        @empty
            <tr><td colspan="10" class="px-3 py-6 text-center text-slate-500">No activity in this period.</td></tr>
        @endforelse
        </tbody>
        @if ($rows->count() > 1)
            <tfoot class="border-t border-slate-200 font-medium"><tr>
                <td class="px-3 py-2">Total</td><td class="px-3 py-2">{{ $rows->sum('found') }}</td><td class="px-3 py-2">{{ $rows->sum('checked') }}</td>
                @foreach (\App\Models\Site::STATUSES as $key => $label)<td class="px-3 py-2">{{ $rows->sum(fn ($r) => $r['statuses'][$key] ?? 0) }}</td>@endforeach
            </tr></tfoot>
        @endif
    </table>
</div>
@endsection
