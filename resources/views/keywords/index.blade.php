@extends('layouts.app')

@section('title', 'Keywords')

@section('content')
<div class="mb-4 flex flex-wrap items-center justify-between gap-3">
    <h1 class="text-xl font-semibold">Keywords</h1>
    <div class="flex flex-wrap items-center gap-4 text-sm">
        <a href="{{ route('keywords.research.index') }}" class="rounded bg-emerald-600 px-3 py-1.5 font-medium text-white hover:bg-emerald-700">+ Keyword Research</a>
        <a href="{{ route('keywords.kpi') }}" class="text-sky-700 underline">Keywords KPI</a>
    </div>
</div>

@if ($errors->any())
    <p class="mb-4 rounded border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-700" role="alert">{{ $errors->first() }}</p>
@endif

<details class="mb-4 rounded-lg border border-slate-200 bg-white p-4 text-sm" @if ($errors->has('keywords')) open @endif>
    <summary class="cursor-pointer font-medium">Add keywords by hand</summary>
    <form method="POST" action="{{ route('keywords.store') }}" class="mt-3">
        @csrf
        <label for="keywords" class="mb-1 block">One per line (at most 3,000 at a time)</label>
        <textarea id="keywords" name="keywords" rows="3" required class="w-full rounded border border-slate-300 px-3 py-2">{{ old('keywords') }}</textarea>
        <div class="mt-2 flex items-center gap-4">
            <button class="rounded bg-sky-700 px-3 py-1.5 font-medium text-white hover:bg-sky-800">Add</button>
            <label><input type="checkbox" name="urgent" value="1"> Urgent: search these first</label>
        </div>
    </form>
</details>

@include('keywords._filters', ['action' => route('keywords.index'), 'statuses' => true])

<div class="mb-3 flex flex-wrap items-center gap-3 text-xs text-slate-600">
    <span>A keyword leaves this page once its search finishes: it moves to <a href="{{ route('keywords.kpi') }}" class="font-semibold text-sky-700 hover:underline">Keywords KPI</a>, where you can search it again.</span>
    <span class="ml-auto flex items-center gap-2">
        <span id="kwAutoStatus" class="text-emerald-700"></span>
        <label class="flex items-center gap-1 text-slate-700" title="For an always-on PC: 30-90 s between pages, 2-5 min between keywords, at most 5 pages a keyword and 40 Google pages an hour. After a Google block it waits 4 hours and tries once more by itself.">
            <input type="checkbox" id="kwSafeMode" onchange="localStorage.setItem('kw_safe_mode', this.checked ? '1' : '0')"> Safe mode (slow)
        </label>
        <button type="button" id="kwAutoBtn" onclick="toggleAutoRun()" title="Search every Pending keyword on this page, one at a time. Keep this tab open."
                class="rounded-md border border-slate-300 bg-white px-3 py-1.5 font-medium text-slate-700 hover:bg-slate-50">Auto-run pending: Off</button>
    </span>
</div>

{{-- Hidden until a row is ticked (or a queue runs). Search Selected runs the ticked keywords one at a time: the extension drives one search at a time. --}}
<div id="bulkBar" class="mb-3 flex hidden items-center gap-3 rounded-md border border-emerald-200 bg-emerald-50 px-4 py-2 text-sm">
    <span class="font-medium text-emerald-900"><span id="bulkCount">0</span> selected</span>
    <span id="bulkQueueStatus" class="text-xs text-emerald-700"></span>
    <button type="button" id="bulkQueueStop" onclick="stopBulkQueue()" class="hidden rounded-md bg-red-600 px-2 py-1 text-xs font-medium text-white hover:bg-red-700">Stop Queue</button>
    <div class="ml-auto flex flex-wrap gap-2 text-xs">
        <button type="button" onclick="bulkSearchSelected()" class="rounded-md bg-sky-700 px-3 py-1.5 font-medium text-white hover:bg-sky-800">Search Selected</button>
        <button type="button" onclick="setUrgent(selectedRunIds(), true)" class="rounded-md bg-amber-600 px-3 py-1.5 font-medium text-white hover:bg-amber-700">Mark Urgent</button>
        <button type="button" onclick="setUrgent(selectedRunIds(), false)" class="rounded-md border border-slate-300 bg-white px-3 py-1.5 font-medium text-slate-700 hover:bg-slate-50">Remove Urgent</button>
        <button type="button" onclick="bulkDeleteSelected()" class="rounded-md bg-red-600 px-3 py-1.5 font-medium text-white hover:bg-red-700">Delete Selected</button>
        <button type="button" onclick="clearSelection()" class="rounded-md border border-slate-300 bg-white px-3 py-1.5 text-slate-700 hover:bg-slate-50">Clear</button>
    </div>
</div>

<div class="overflow-x-auto rounded-lg border border-slate-200 bg-white">
    <table class="w-full text-left text-sm">
        <thead class="text-slate-500"><tr>
            <th class="w-8 px-3 py-2"><input type="checkbox" id="selectAllCheckbox" aria-label="Select all" onchange="toggleSelectAll(this)"></th>
            <th class="px-3 py-2">Keyword</th>
            <th class="px-3 py-2" title="Urgent keywords are listed first and searched first.">Urgent</th>
            <th class="px-3 py-2" title="Keywords added together with this one (same person, same moment), and how many of them are not searched yet.">Batch</th>
            <th class="px-3 py-2">Added by</th>
            <th class="px-3 py-2">Status</th>
            <th class="px-3 py-2">Actions</th>
            <th class="px-3 py-2" title="The day this row's search finished.">Search date</th>
            @include('keywords._run-cells', ['head' => true])
        </tr></thead>
        <tbody>
        @forelse ($runs as $run)
            @php($kw = $run->keyword)
            @php($batch = $batches[$kw->user_id.'|'.$kw->created_at] ?? null)
            <tr class="border-t border-slate-100 align-top" data-kw-row="{{ $run->id }}" data-status="{{ $run->status }}" data-control="{{ $run->control }}"
                data-own="1" data-has-lead-name="1" data-has-project="1" data-urgent="{{ $kw->urgent ? '1' : '0' }}">
                <td class="px-3 py-2"><input type="checkbox" data-kw-checkbox data-run-id="{{ $run->id }}" data-kw-id="{{ $kw->id }}" data-kw-keyword="{{ $kw->keyword }}"
                                             aria-label="Select {{ $kw->keyword }}" onchange="onRowCheckboxChange()"></td>
                <td class="px-3 py-2">{{ $kw->keyword }}</td>
                <td class="px-3 py-2"><input type="checkbox" aria-label="Urgent: {{ $kw->keyword }}" @checked($kw->urgent) onchange="setUrgent([{{ $run->id }}], this.checked)"></td>
                <td class="whitespace-nowrap px-3 py-2">
                    @if ($batch && $batch['total'] > 1)
                        <a href="{{ route('keywords.index', ['batch' => $kw->user_id.'|'.$kw->created_at]) }}" class="text-sky-700 hover:underline" title="Show only this batch">
                            <span class="font-semibold">{{ number_format($batch['total']) }}</span><span class="block text-xs text-slate-500">{{ number_format($batch['left']) }} left</span>
                        </a>
                    @else — @endif
                </td>
                <td class="px-3 py-2">{{ $kw->user?->name ?? '—' }}</td>
                <td class="px-3 py-2">
                    @include('keywords._status', ['run' => $run])
                </td>
                <td class="px-3 py-2">@include('keywords._actions', ['run' => $run, 'again' => 'Search again'])</td>
                <td class="whitespace-nowrap px-3 py-2 text-xs">{{ $run->searched_at?->format('j M Y') ?? 'Not yet searched' }}</td>
                @include('keywords._run-cells', ['run' => $run])
            </tr>
        @empty
            <tr><td colspan="19" class="px-3 py-6 text-center text-slate-500">
                @if (request()->hasAny(['search', 'status', 'date_from', 'date_to', 'member', 'batch'])) No keywords match these filters. @else No keywords waiting. Use Keyword Research or add some by hand. @endif
            </td></tr>
        @endforelse
        </tbody>
    </table>
</div>
<div class="mt-3">{{ $runs->links() }}</div>

@include('keywords._search-js')
@include('keywords._delete-js')
<script>
    // The reload re-sorts the list; a running queue lives in sessionStorage and carries on.
    function setUrgent(ids, urgent) {
        if (ids.length === 0) return;
        fetch(@json(route('keywords.urgent')), {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrfToken() },
            body: JSON.stringify({ ids, urgent }),
        }).then(r => { if (!r.ok) throw new Error(); location.reload(); })
          .catch(() => { alert('Could not change Urgent. Please try again.'); location.reload(); });
    }

    // ── Row selection (checkboxes + bulk bar) ──────────────────────────────────
    function getCheckboxes() { return Array.from(document.querySelectorAll('[data-kw-checkbox]')); }
    function getSelectedCheckboxes() { return getCheckboxes().filter(cb => cb.checked); }
    function selectedRunIds() { return getSelectedCheckboxes().map(cb => cb.dataset.runId); }
    function toggleSelectAll(master) { getCheckboxes().forEach(cb => { cb.checked = master.checked; }); updateBulkBar(); }
    function onRowCheckboxChange() {
        const boxes = getCheckboxes(), checked = boxes.filter(cb => cb.checked).length;
        const master = document.getElementById('selectAllCheckbox');
        master.checked = boxes.length > 0 && checked === boxes.length;
        master.indeterminate = checked > 0 && checked < boxes.length;
        updateBulkBar();
    }
    function updateBulkBar() {
        document.getElementById('bulkCount').textContent = getSelectedCheckboxes().length;
        // Stays visible while a queue runs, so Stop Queue is always reachable.
        document.getElementById('bulkBar').classList.toggle('hidden', getSelectedCheckboxes().length === 0 && loadBulkQueue().length === 0);
    }
    function clearSelection() { getCheckboxes().forEach(cb => { cb.checked = false; }); onRowCheckboxChange(); }
    function bulkDeleteSelected() { deleteRuns(selectedRunIds()); }

    // ── Search Selected: a queue, one keyword at a time ────────────────────────
    // The queue is kept in sessionStorage so it survives the reload after each search; after a reload
    // it waits for the extension (GET_STATE) instead of starting the running keyword again.
    const BULK_QUEUE_KEY = 'kw_bulk_search_queue';
    function saveBulkQueue(queue) { sessionStorage.setItem(BULK_QUEUE_KEY, JSON.stringify(queue)); }
    function loadBulkQueue() { try { return JSON.parse(sessionStorage.getItem(BULK_QUEUE_KEY) || '[]'); } catch (e) { return []; } }
    // Stop Queue / a Stop clears the queue: auto-run goes off too, or it would refill it.
    function clearBulkQueue() { sessionStorage.removeItem(BULK_QUEUE_KEY); if (autoRunOn()) setAutoRun(false); }

    function setBulkQueueStatus(text) {
        document.getElementById('bulkQueueStatus').textContent = text;
        document.getElementById('bulkQueueStop').classList.toggle('hidden', !text);
        if (text) document.getElementById('bulkBar').classList.remove('hidden');
    }

    function rowItem(row) {
        const cb = row.querySelector('[data-kw-checkbox]');
        return { id: cb.dataset.kwId, runId: cb.dataset.runId, keyword: cb.dataset.kwKeyword, started: false };
    }

    function bulkSearchSelected() {
        const items = getSelectedCheckboxes().map(cb => cb.closest('tr'))
            .filter(row => row.dataset.status !== 'searching' && row.querySelector('[data-kw-search-btn]')).map(rowItem);
        if (items.length === 0) { alert('None of the ticked keywords can be searched now (already running).'); return; }
        if (!extensionReady()) return;
        saveBulkQueue(items);
        runBulkQueue();
    }

    // Urgent keywords jump the waiting queue; with Auto-run on, ones marked or added since it was built join it.
    function urgentFirst(queue) {
        if (queue.length === 0 || queue[0].started) return queue;
        const isUrgent = item => document.querySelector(`[data-kw-row="${item.runId}"]`)?.dataset.urgent === '1';
        if (autoRunOn()) {
            const fresh = autoRunItems().filter(isUrgent).filter(i => !queue.some(q => q.runId === i.runId));
            markAutoTried(fresh);
            queue = fresh.concat(queue);
        }
        queue.sort((a, b) => isUrgent(b) - isUrgent(a));
        saveBulkQueue(queue);
        return queue;
    }

    function runBulkQueue() {
        const queue = urgentFirst(loadBulkQueue());
        if (queue.length === 0) {
            // Ran out by itself (not a Stop): auto-run may refill it from the page.
            sessionStorage.removeItem(BULK_QUEUE_KEY);
            setBulkQueueStatus('');
            autoRunNext();
            return;
        }
        const item = queue[0];
        setBulkQueueStatus(`Running "${item.keyword}": ${queue.length} left in the queue…`);
        if (!item.started) {
            const btn = document.querySelector(`[data-kw-row="${item.runId}"] [data-kw-search-btn]`);
            if (!btn) {
                // Not on this page (another page of the list): skip it, and let auto-run take it when it is back.
                try { sessionStorage.setItem(AUTO_TRIED_KEY, JSON.stringify(autoTried().filter(id => String(id) !== String(item.runId)))); } catch (e) {}
                queue.shift();
                saveBulkQueue(queue);
                runBulkQueue();
                return;
            }
            item.started = true;
            saveBulkQueue(queue);
            runKeywordSearch(item.id, item.keyword, btn, item.runId);
        }
        pollUntilIdle(() => {
            const still = loadBulkQueue();
            if (still.length === 0) return; // cleared meanwhile
            still.shift();
            saveBulkQueue(still);
            runBulkQueue();
        });
    }

    function pollUntilIdle(onIdle) {
        const check = () => {
            if (loadBulkQueue().length === 0) return;
            messageExtension('GET_STATE', (response) => {
                const status = response && response.state && response.state.status;
                if (['searching', 'paused', 'captcha'].includes(status)) { setTimeout(check, 3000); return; }
                onIdle();
            });
        };
        setTimeout(check, 3000);
    }

    // Stop Queue: drop everything waiting AND stop the search running now.
    function stopBulkQueue() {
        if (!confirm('Stop the queue and the search that is running now?')) return;
        clearBulkQueue();
        setBulkQueueStatus('');
        document.querySelectorAll('tr[data-status="searching"]').forEach(row => stopRun(row, ''));
        kwToast('Queue cleared.');
    }

    // ── Auto-run pending ───────────────────────────────────────────────────────
    // Per tab (sessionStorage), so two open tabs never both drive the extension. While it is on and nothing
    // is queued or searching, the Pending rows go into the queue top to bottom; the reload after each search
    // picks up the next ones. Stop Queue or a Stop switches it off.
    const AUTO_RUN_KEY = 'kw_auto_run';
    const AUTO_TRIED_KEY = 'kw_auto_run_tried'; // rows this tab already queued: one that failed to start is not retried in a loop
    function autoRunOn() { try { return sessionStorage.getItem(AUTO_RUN_KEY) === '1'; } catch (e) { return false; } }
    function autoTried() { try { return JSON.parse(sessionStorage.getItem(AUTO_TRIED_KEY) || '[]'); } catch (e) { return []; } }
    function markAutoTried(items) { try { sessionStorage.setItem(AUTO_TRIED_KEY, JSON.stringify(autoTried().concat(items.map(i => i.runId)))); } catch (e) {} }
    function setAutoStatus(text) { document.getElementById('kwAutoStatus').textContent = text; }
    function setAutoRun(on) {
        try { on ? sessionStorage.setItem(AUTO_RUN_KEY, '1') : sessionStorage.removeItem(AUTO_RUN_KEY); } catch (e) {}
        const btn = document.getElementById('kwAutoBtn');
        btn.textContent = 'Auto-run pending: ' + (on ? 'On' : 'Off');
        ['bg-emerald-600', 'text-white', 'border-emerald-600'].forEach(c => btn.classList.toggle(c, on));
        ['bg-white', 'text-slate-700'].forEach(c => btn.classList.toggle(c, !on));
        if (!on) setAutoStatus('');
    }
    function autoRunItems() {
        const tried = new Set(autoTried().map(String));
        return Array.from(document.querySelectorAll('tr[data-kw-row][data-status="pending"]'))
            .filter(row => !tried.has(String(row.dataset.kwRow)) && row.querySelector('[data-kw-search-btn]')).map(rowItem);
    }
    function autoRunNext() {
        if (!autoRunOn() || loadBulkQueue().length > 0) return;
        if (searchingRows().length > 0) { setAutoStatus('Auto-run: waiting for the search that is running now…'); return; }
        const items = autoRunItems();
        if (items.length === 0) { setAutoStatus('Auto-run: no pending keywords left on this page.'); return; }
        if (!extensionAvailable()) { setAutoStatus('Auto-run: the SERP extension is not reachable in this browser.'); return; }
        setAutoStatus('Auto-run: ' + items.length + ' pending keyword(s) queued.');
        markAutoTried(items);
        saveBulkQueue(items);
        runBulkQueue();
    }
    function toggleAutoRun() {
        if (autoRunOn()) { setAutoRun(false); kwToast('Auto-run is off. A search running now carries on; use Stop to end it.'); return; }
        if (!extensionReady()) return;
        try { sessionStorage.removeItem(AUTO_TRIED_KEY); } catch (e) {}
        setAutoRun(true);
        autoRunNext();
    }

    document.addEventListener('DOMContentLoaded', () => {
        // ?autorun=1: opened by Keyword Research after it added its keywords.
        if (new URLSearchParams(location.search).has('autorun')) {
            history.replaceState(null, '', location.pathname);
            if (!autoRunOn()) { toggleAutoRun(); return; }
        }
        setAutoRun(autoRunOn());
        document.getElementById('kwSafeMode').checked = localStorage.getItem('kw_safe_mode') === '1';
        if (loadBulkQueue().length > 0 && extensionReady()) runBulkQueue(); else autoRunNext();
    });
</script>
@endsection
