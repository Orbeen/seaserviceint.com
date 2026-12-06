@extends('layouts.app')

@section('title', 'Email finder')

@section('content')
<h1 class="mb-1 text-xl font-semibold">Email finder</h1>
<p class="mb-4 text-sm text-slate-500">
    Tries the usual addresses (info@, ops@, crewing@ …) at a company's domain and lists the ones its mail server says exist. Nothing is sent.
    A domain is asked once and remembered for {{ \App\Http\Controllers\FinderController::KEEP_DAYS }} days.
</p>

<form method="POST" action="{{ route('finder.store') }}" class="mb-6 rounded-lg border border-slate-200 bg-white p-4">
    @csrf
    <label for="domains" class="mb-1 block text-sm font-medium">Websites or domains (up to {{ \App\Http\Controllers\FinderController::PER_SUBMIT }}, one per line)</label>
    <textarea id="domains" name="domains" rows="3" required class="w-full rounded border border-slate-300 px-3 py-2 text-sm" placeholder="example.com&#10;https://www.another-shipping.com">{{ old('domains') }}</textarea>
    @error('domains') <p class="mt-1 text-sm text-red-600" role="alert">{{ $message }}</p> @enderror
    <div class="mt-3 flex flex-wrap items-center gap-3">
        <button class="rounded bg-sky-700 px-4 py-2 font-medium text-white hover:bg-sky-800" onclick="this.textContent = 'Asking the mail servers…'">Find emails</button>
        <span class="text-xs text-slate-500">{{ $left }} of {{ \App\Http\Controllers\FinderController::PER_DAY }} new domains left today. Each takes a few seconds.</span>
    </div>
</form>

@if ($just->isNotEmpty())
    @php($emails = $just->flatMap(fn ($f) => collect($f->found)->map(fn ($e) => $e.', '.$f->domain)))
    <section class="mb-6 rounded-lg border border-emerald-300 bg-emerald-50 p-4" aria-labelledby="results">
        <h2 id="results" class="mb-3 font-semibold text-emerald-900">Results</h2>
        <ul class="mb-4 space-y-2 text-sm">
            @foreach ($just as $f)
                <li>
                    <span class="font-medium">{{ $f->domain }}</span>:
                    @if ($f->status === 'ok')
                        {{ $f->found ? implode(', ', $f->found) : 'none of the tried addresses exist' }}
                    @elseif ($f->status === 'catch_all')
                        <span class="text-amber-800">accepts any address, so its answers prove nothing. Look for emails on the website instead.</span>
                    @else
                        <span class="text-amber-800">no clear answer</span> <span class="text-xs text-slate-500">({{ $f->reply }})</span>
                    @endif
                </li>
            @endforeach
        </ul>
        @if ($emails->isNotEmpty())
            <form method="POST" action="{{ route('leads.store') }}">
                @csrf
                <input type="hidden" name="phase" value="2">
                <label for="leads" class="mb-1 block text-sm font-medium">Add to Leads as Phase 2 (they get the Phase 2 emails): one per line as "email, company, department". Change the company and add the department, delete lines you don't want.</label>
                <textarea id="leads" name="leads" rows="{{ min(12, $emails->count() + 1) }}" class="w-full rounded border border-slate-300 px-3 py-2 font-mono text-sm">{{ old('leads', $emails->implode("\n")) }}</textarea>
                <button class="mt-2 rounded bg-emerald-700 px-4 py-2 font-medium text-white hover:bg-emerald-800" onclick="return confirm('Add these addresses to Leads? Their emails start going out.')">Add to Leads</button>
            </form>
        @endif
    </section>
@endif
@error('leads') <p class="mb-4 rounded border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-700" role="alert">{{ $message }}</p> @enderror

<details class="mb-6 rounded-lg border border-slate-200 bg-white p-4">
    <summary class="cursor-pointer text-sm font-medium">Addresses to try (the first {{ \App\Leads\AddressCheck::MAX_NAMES }} are used, most useful first)</summary>
    <form method="POST" action="{{ route('finder.names') }}" class="mt-3">
        @csrf
        @method('PUT')
        <label for="finder_names" class="mb-1 block text-xs text-slate-500">The part before the @, one per line. Asking more than {{ \App\Leads\AddressCheck::MAX_NAMES }} at one company looks like harvesting addresses and can get our server blocked.</label>
        <textarea id="finder_names" name="finder_names" rows="10" class="w-full rounded border border-slate-300 px-3 py-2 font-mono text-sm">{{ old('finder_names', $names) }}</textarea>
        @error('finder_names') <p class="mt-1 text-sm text-red-600" role="alert">{{ $message }}</p> @enderror
        <button class="mt-2 rounded border border-slate-300 px-3 py-1.5 text-sm hover:bg-slate-50">Save</button>
    </form>
</details>

<h2 class="mb-2 font-medium">Recent domains</h2>
<div class="overflow-x-auto rounded-lg border border-slate-200 bg-white">
    <table class="w-full text-left text-sm">
        <thead class="text-slate-500"><tr><th class="px-3 py-2">Domain</th><th class="px-3 py-2">Answer</th><th class="px-3 py-2">Addresses that exist</th><th class="px-3 py-2">Checked</th></tr></thead>
        <tbody>
        @forelse ($recent as $f)
            <tr class="border-t border-slate-100 align-top">
                <td class="px-3 py-2">{{ $f->domain }}</td>
                <td class="px-3 py-2" title="{{ $f->reply }}">{{ \App\Models\DomainFind::STATUSES[$f->status] ?? $f->status }}</td>
                <td class="px-3 py-2">{{ implode(', ', $f->found) ?: '—' }}</td>
                <td class="px-3 py-2 text-slate-500">{{ $f->checked_at->format('j M, H:i') }}</td>
            </tr>
        @empty
            <tr><td colspan="4" class="px-3 py-6 text-center text-slate-500">No domains checked yet.</td></tr>
        @endforelse
        </tbody>
    </table>
</div>
@endsection
