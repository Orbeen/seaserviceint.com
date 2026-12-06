@extends('layouts.app')

@section('title', 'Check by List')

@section('content')
<div class="mb-4 flex flex-wrap items-center justify-between gap-3">
    <h1 class="text-xl font-semibold">Check by List</h1>
    <a href="{{ route('analyzer.index') }}" class="text-sm text-sky-700 underline">Back to Analyzer</a>
</div>

@php($tally = $rows->countBy('where'))
<p class="mb-3 text-sm text-slate-600">{{ $rows->count() }} checked: @foreach ($tally as $where => $n){{ $n }} {{ mb_strtolower($where) }}@if (! $loop->last), @endif @endforeach. Nothing was changed.</p>

<div class="overflow-x-auto rounded-lg border border-slate-200 bg-white">
    <table class="w-full text-left text-sm">
        <thead class="text-slate-500"><tr><th class="px-3 py-2">You pasted</th><th class="px-3 py-2">Website</th><th class="px-3 py-2">Where it is</th><th class="px-3 py-2">Email</th><th class="px-3 py-2">Note</th></tr></thead>
        <tbody>
        @foreach ($rows as $row)
            <tr class="border-t border-slate-100 align-top">
                <td class="px-3 py-2 text-slate-500">{{ $row['raw'] }}</td>
                <td class="px-3 py-2">{{ $row['domain'] ?? '—' }}</td>
                <td class="px-3 py-2">
                    @if ($row['site'])<a href="{{ route('analyzer.index', ['status' => $row['site']->status, 'q' => $row['domain']]) }}" class="text-sky-700 underline">{{ $row['where'] }}</a>@else{{ $row['where'] }}@endif
                </td>
                <td class="px-3 py-2">{{ $row['site']?->email ?? '—' }}</td>
                <td class="px-3 py-2">{{ $row['site']?->note }}</td>
            </tr>
        @endforeach
        </tbody>
    </table>
</div>

<form method="POST" action="{{ route('analyzer.store') }}" class="mt-4 text-sm">
    @csrf
    <input type="hidden" name="domains" value="{{ $text }}">
    <button class="rounded bg-sky-700 px-3 py-1.5 font-medium text-white">Add the ones not in Analyzer</button>
    <span class="ml-2 text-xs text-slate-500">Blocked websites, leads and ones already here are skipped.</span>
</form>
@endsection
