@extends('layouts.app')

@section('title', 'Keywords')

@section('content')
<div class="mb-4 flex flex-wrap items-center justify-between gap-3">
    <h1 class="text-xl font-semibold">Keywords</h1>
    <div class="flex flex-wrap items-center gap-4 text-sm">
        <label><input type="checkbox" id="kwAuto"> Auto-run (search pending ones one by one)</label>
        <label><input type="checkbox" id="kwSafe"> Safe mode (slow)</label>
        <a href="{{ route('keywords.research.index') }}" class="text-sky-700 underline">Keyword Research</a>
    </div>
</div>
<p class="mb-4 text-sm text-slate-600">Searching needs Chrome with the SERP Scrapper extension (version 1.5.5 or newer). Keep this page open while it searches.</p>

@if ($errors->any())
    <p class="mb-4 rounded border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-700" role="alert">{{ $errors->first() }}</p>
@endif

<form method="POST" action="{{ route('keywords.store') }}" class="mb-4 rounded-lg border border-slate-200 bg-white p-4">
    @csrf
    <label for="keywords" class="mb-1 block text-sm font-medium">Add keywords, one per line</label>
    <textarea id="keywords" name="keywords" rows="3" required class="w-full rounded border border-slate-300 px-3 py-2 text-sm">{{ old('keywords') }}</textarea>
    <div class="mt-2 flex items-center gap-4 text-sm">
        <button class="rounded bg-sky-700 px-3 py-1.5 font-medium text-white hover:bg-sky-800">Add</button>
        <label><input type="checkbox" name="urgent" value="1"> Urgent: search these first</label>
    </div>
</form>

<form method="POST" action="{{ route('keywords.destroy') }}" id="kwDelete" onsubmit="return confirm('Delete the ticked keywords?')">@csrf @method('DELETE')</form>

<div class="overflow-x-auto rounded-lg border border-slate-200 bg-white">
    <table class="w-full text-left text-sm">
        <thead class="text-slate-500"><tr>
            <th class="w-8 px-3 py-2"></th><th class="px-3 py-2">Keyword</th><th class="px-3 py-2">Status</th><th class="px-3 py-2">Found / new</th><th class="px-3 py-2">Searched</th><th class="px-3 py-2">Action</th>
        </tr></thead>
        <tbody>
        @forelse ($keywords as $k)
            @php($searching = $k->status === 'searching')
            <tr class="border-t border-slate-100 align-top" data-kw-row="{{ $k->id }}" data-status="{{ $k->status }}" data-control="{{ $k->control }}" data-own="1">
                <td class="px-3 py-2"><input type="checkbox" name="ids[]" value="{{ $k->id }}" form="kwDelete" aria-label="Select {{ $k->keyword }}"></td>
                <td class="px-3 py-2">{{ $k->keyword }}
                    @if ($k->urgent)<span class="rounded bg-amber-100 px-1.5 text-xs text-amber-800">Urgent</span>@endif
                    @if ($k->last_error)<span class="block text-xs text-red-700">{{ $k->last_error }}</span>@endif</td>
                <td class="px-3 py-2"><span data-kw-status-badge class="rounded-full bg-slate-100 px-2 py-0.5 text-xs">{{ ucfirst($k->status) }}</span></td>
                <td class="px-3 py-2">{{ $k->results_count === null ? '—' : $k->results_count.' / '.$k->added_count }}</td>
                <td class="px-3 py-2">{{ $k->searched_at?->format('j M Y H:i') ?? '—' }}</td>
                <td class="px-3 py-2" data-kw-actions>
                    <button type="button" data-kw-search-btn data-keyword="{{ $k->keyword }}" @disabled($searching) class="rounded-md bg-sky-700 px-3 py-1 text-xs font-medium text-white disabled:opacity-50"
                            onclick="runKeywordSearch({{ $k->id }}, this.dataset.keyword, this, {{ $k->id }})">{{ $searching ? 'Searching…' : ($k->status === 'pending' ? 'Search' : 'Search again') }}</button>
                    @if ($searching)
                        <button type="button" data-kw-pause-btn onclick="pauseOrResume(this)" class="rounded-md bg-amber-600 px-3 py-1 text-xs font-medium text-white disabled:opacity-50">Pause</button>
                        <button type="button" data-kw-stop-btn onclick="stopSearch(this)" class="rounded-md bg-red-600 px-3 py-1 text-xs font-medium text-white disabled:opacity-50">Stop</button>
                    @endif
                </td>
            </tr>
        @empty
            <tr><td colspan="6" class="px-3 py-6 text-center text-slate-500">No keywords yet.</td></tr>
        @endforelse
        </tbody>
    </table>
</div>
<div class="mt-3 flex items-center justify-between gap-3">
    <button form="kwDelete" class="rounded border border-slate-300 bg-white px-3 py-1.5 text-sm">Delete ticked</button>
    {{ $keywords->links() }}
</div>

@include('keywords._search-js')
<script>
    for (const [id, key] of [['kwAuto', 'kw_auto'], ['kwSafe', 'kw_safe_mode']]) {
        const box = document.getElementById(id);
        box.checked = localStorage.getItem(key) === '1';
        box.onchange = () => { localStorage.setItem(key, box.checked ? '1' : ''); if (key === 'kw_auto') autoNext(); };
    }
    // Auto-run: the page reloads when a search ends, then the next pending keyword starts after a pause.
    function autoNext() {
        clearTimeout(window.kwAutoTimer);
        if (!document.getElementById('kwAuto').checked) return;
        window.kwAutoTimer = setTimeout(() => {
            const btn = document.querySelector('tr[data-status="pending"] [data-kw-search-btn]');
            if (btn && !document.querySelector('tr[data-status="searching"]')) btn.click();
        }, 20000 + Math.random() * 40000);
    }
    autoNext();
</script>
@endsection
