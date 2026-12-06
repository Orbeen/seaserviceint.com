@extends('layouts.app')

@section('title', 'Keywords KPI')

@section('content')
<div class="mb-4 flex flex-wrap items-center justify-between gap-3">
    <h1 class="text-xl font-semibold">Keywords KPI</h1>
    <a href="{{ route('keywords.index') }}" class="text-sm text-sky-700 underline">Keywords</a>
</div>

<p class="mb-4 rounded-lg border border-amber-100 bg-amber-50 p-3 text-xs text-slate-700">
    <b class="text-slate-900">Finished keywords, one row per search.</b> A keyword moves here from the Keywords page once a search finishes.
    <b>Search again</b> on its newest row starts a new search: a separate row with its own date, results and websites, never merged with the earlier one.
    The website counts are live: they change as the checker works through the websites.
</p>

<div class="mb-4 grid max-w-4xl grid-cols-2 gap-3 sm:grid-cols-4">
    @foreach (['Done searches' => number_format($doneRuns), 'Keywords' => number_format($keywords), 'Total results' => number_format($results), 'Average duration' => \App\Models\KeywordRun::formatDuration($avgDuration)] as $label => $value)
        <div class="rounded-lg border border-slate-200 bg-white p-3">
            <div class="text-xs uppercase text-slate-500">{{ $label }}</div>
            <div class="text-2xl font-bold text-slate-900">{{ $value }}</div>
            @if ($loop->last)<div class="text-xs text-slate-500">{{ number_format($timed) }} of {{ number_format($doneRuns) }} timed</div>@endif
        </div>
    @endforeach
</div>

@include('keywords._filters', ['action' => route('keywords.kpi')])

<div class="overflow-x-auto rounded-lg border border-slate-200 bg-white">
    <table class="w-full text-left text-sm">
        <thead class="text-slate-500"><tr>
            <th class="px-3 py-2" title="The day this search ran.">Search date</th>
            <th class="px-3 py-2">Keyword</th>
            <th class="px-3 py-2">Added by</th>
            <th class="px-3 py-2">Status</th>
            <th class="px-3 py-2">Actions</th>
            @include('keywords._run-cells', ['head' => true])
        </tr></thead>
        <tbody>
        @forelse ($runs as $run)
            <tr class="border-t border-slate-100 align-top" data-kw-row="{{ $run->id }}" data-status="{{ $run->status }}" data-control="{{ $run->control }}" data-own="1" data-has-lead-name="1" data-has-project="1">
                <td class="whitespace-nowrap px-3 py-2 text-xs">{{ ($run->searched_at ?? $run->created_at)->format('j M Y') }}</td>
                <td class="px-3 py-2">{{ $run->keyword->keyword }}</td>
                <td class="px-3 py-2">{{ $run->keyword->user?->name ?? '—' }}</td>
                <td class="px-3 py-2">@include('keywords._status', ['run' => $run])</td>
                <td class="px-3 py-2">@include('keywords._actions', ['run' => $run, 'again' => 'Search again'])</td>
                @include('keywords._run-cells', ['run' => $run])
            </tr>
        @empty
            <tr><td colspan="16" class="px-3 py-6 text-center text-slate-500">No finished keywords yet: a keyword moves here once its search finishes.</td></tr>
        @endforelse
        </tbody>
    </table>
</div>
<div class="mt-3">{{ $runs->links() }}</div>

@include('keywords._search-js')
@include('keywords._delete-js')
@endsection
