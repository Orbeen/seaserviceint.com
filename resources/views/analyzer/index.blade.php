@extends('layouts.app')

@section('title', 'Analyzer')

@section('content')
<h1 class="mb-4 text-xl font-semibold">Analyzer</h1>

@foreach ($setup as $problem)
    <p class="mb-3 rounded border border-amber-200 bg-amber-50 px-3 py-2 text-sm text-amber-800">{{ $problem }}</p>
@endforeach
@if ($errors->any())
    <p class="mb-4 rounded border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-700" role="alert">{{ $errors->first() }}</p>
@endif

<details class="mb-4 rounded-lg border border-slate-200 bg-white p-4 text-sm">
    <summary class="cursor-pointer font-medium">Paste websites to check</summary>
    <form method="POST" action="{{ route('analyzer.store') }}" class="mt-3">
        @csrf
        <textarea name="domains" rows="4" required aria-label="Websites, one per line" class="w-full rounded border border-slate-300 px-3 py-2"></textarea>
        <button class="mt-2 rounded bg-sky-700 px-3 py-1.5 font-medium text-white">Add</button>
    </form>
</details>

<nav class="mb-3 flex flex-wrap gap-1 border-b border-slate-200 text-sm" aria-label="Website status">
    @foreach (\App\Models\Site::STATUSES as $key => $label)
        <a href="{{ route('analyzer.index', ['status' => $key]) }}" @if ($status === $key) aria-current="page" @endif
           class="border-b-2 px-3 py-2 {{ $status === $key ? 'border-sky-700 font-medium text-sky-700' : 'border-transparent text-slate-600' }}">{{ $label }} ({{ $counts[$key] ?? 0 }})</a>
    @endforeach
</nav>

<form method="POST" action="{{ route('analyzer.bulk') }}">
    @csrf
    <div class="mb-3 flex flex-wrap items-center gap-3 text-sm">
        @if ($status === 'kept')
            <label>Department
                <select name="department_id" class="rounded border border-slate-300 px-2 py-1">
                    <option value="">None (General emails)</option>
                    @foreach ($departments as $d)<option value="{{ $d->id }}">{{ $d->name }}</option>@endforeach
                </select>
            </label>
            <button name="action" value="add" class="rounded bg-sky-700 px-3 py-1.5 font-medium text-white" onclick="return confirm('Add the ticked websites to Leads? Their emails start going out.')">Add to Leads</button>
        @endif
        @if ($status !== 'added')
            @if ($status !== 'pending')<button name="action" value="recheck" class="rounded border border-slate-300 bg-white px-3 py-1.5">Check again</button>@endif
            <button name="action" value="dismiss" class="rounded border border-slate-300 bg-white px-3 py-1.5">Dismiss</button>
            <button name="action" value="block" class="rounded border border-slate-300 bg-white px-3 py-1.5">Block website</button>
        @endif
    </div>

    <div class="overflow-x-auto rounded-lg border border-slate-200 bg-white">
        <table class="w-full text-left text-sm">
            <thead class="text-slate-500"><tr>
                <th class="w-8 px-3 py-2"><input type="checkbox" aria-label="Select all" onclick="this.closest('table').querySelectorAll('tbody input[type=checkbox]').forEach(c => c.checked = this.checked)"></th>
                <th class="px-3 py-2">Website</th><th class="px-3 py-2">Email</th><th class="px-3 py-2">{{ $status === 'kept' ? 'Company in the greeting' : 'Note' }}</th><th class="px-3 py-2">Words found</th><th class="px-3 py-2">Keyword</th>
            </tr></thead>
            <tbody>
            @forelse ($sites as $site)
                <tr class="border-t border-slate-100 align-top">
                    <td class="px-3 py-2"><input type="checkbox" name="ids[]" value="{{ $site->id }}" aria-label="Select {{ $site->domain }}"></td>
                    <td class="px-3 py-2"><a href="https://{{ $site->domain }}" target="_blank" rel="noopener noreferrer" class="text-sky-700 underline">{{ $site->domain }}</a></td>
                    <td class="px-3 py-2">{{ $site->email ?? '—' }}</td>
                    <td class="px-3 py-2">
                        @if ($status === 'kept')
                            <input name="company[{{ $site->id }}]" value="{{ $site->companyGuess() }}" maxlength="150" aria-label="Company name for {{ $site->domain }}" class="w-full rounded border border-slate-300 px-2 py-1">
                        @else
                            {{ $site->note }}
                        @endif
                    </td>
                    <td class="px-3 py-2">{{ $site->matched_words }}</td>
                    <td class="px-3 py-2">{{ $site->keyword?->keyword ?? '—' }}</td>
                </tr>
            @empty
                <tr><td colspan="6" class="px-3 py-6 text-center text-slate-500">Nothing here.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
</form>
<div class="mt-3">{{ $sites->links() }}</div>
@endsection
