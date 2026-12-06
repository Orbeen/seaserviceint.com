{{-- Search only on a keyword's newest row; older rows are history. A newest row that is done starts a new row. --}}
<div class="inline-flex gap-2" data-kw-actions>
    @if ($run->isLatest)
        <button type="button" data-kw-search-btn @disabled($run->status === 'searching')
                onclick="runKeywordSearch({{ $run->keyword_id }}, {{ Js::from($run->keyword->keyword) }}, this, {{ $run->id }})"
                class="whitespace-nowrap rounded-md bg-sky-700 px-3 py-1 text-xs font-medium text-white hover:bg-sky-800 disabled:opacity-50">{{ $run->status === 'searching' ? 'Searching…' : ($run->status === 'pending' ? 'Search' : $again) }}</button>
        @if ($run->status === 'searching')
            <button type="button" data-kw-pause-btn onclick="pauseOrResume(this)" class="rounded-md bg-amber-600 px-3 py-1 text-xs font-medium text-white hover:bg-amber-700">{{ $run->control === 'paused' ? 'Resume' : 'Pause' }}</button>
            <button type="button" data-kw-stop-btn onclick="stopSearch(this)" @disabled($run->control === 'stop') class="rounded-md bg-red-600 px-3 py-1 text-xs font-medium text-white hover:bg-red-700">Stop</button>
        @endif
    @elseif ($run->status === 'searching')
        {{-- An older row of a keyword with a newer row: no extension runs it, so Stop only closes it. --}}
        <button type="button" data-kw-stop-btn data-orphan onclick="stopSearch(this)" title="This search is not running any more: close it" class="rounded-md bg-red-600 px-3 py-1 text-xs font-medium text-white hover:bg-red-700">Stop</button>
    @endif
    <button type="button" onclick="deleteRuns([{{ $run->id }}], {{ Js::from($run->keyword->keyword) }})" class="rounded-md border border-slate-300 bg-white px-3 py-1 text-xs text-slate-700 hover:bg-slate-50">Delete</button>
</div>
