{{-- Filters shared by Keywords and Keywords KPI, plus the SERP Scrapper extension check. --}}
@php($serpMin = '1.5.5')
<form method="GET" action="{{ $action }}" class="mb-4 flex flex-wrap items-end gap-3 rounded-lg border border-slate-200 bg-white p-4 text-sm">
    <label class="block">Keyword
        <input type="search" name="search" value="{{ request('search') }}" placeholder="Search keyword…" class="mt-1 block rounded border border-slate-300 px-2 py-1.5">
    </label>
    <label class="block">Search date from
        <input type="date" name="date_from" value="{{ request('date_from') }}" class="mt-1 block rounded border border-slate-300 px-2 py-1.5">
    </label>
    <label class="block">to
        <input type="date" name="date_to" value="{{ request('date_to') }}" class="mt-1 block rounded border border-slate-300 px-2 py-1.5">
    </label>
    <label class="block">Added by
        <select name="member" class="mt-1 block rounded border border-slate-300 px-2 py-1.5">
            <option value="">Everyone</option>
            @foreach ($users as $u)<option value="{{ $u->id }}" @selected((string) request('member') === (string) $u->id)>{{ $u->name }}</option>@endforeach
        </select>
    </label>
    @if ($statuses ?? false)
        <label class="block">Status
            <select name="status" class="mt-1 block rounded border border-slate-300 px-2 py-1.5">
                <option value="">All</option>
                @foreach (['pending' => 'Pending', 'searching' => 'Searching', 'error' => 'Error'] as $key => $label)<option value="{{ $key }}" @selected(request('status') === $key)>{{ $label }}</option>@endforeach
            </select>
        </label>
    @endif
    <label class="block">Rows
        <select name="per_page" class="mt-1 block rounded border border-slate-300 px-2 py-1.5">
            @foreach ($pageSizes as $n)<option value="{{ $n }}" @selected((int) request('per_page', 100) === $n)>{{ $n }}</option>@endforeach
        </select>
    </label>
    @if (request('batch'))<input type="hidden" name="batch" value="{{ request('batch') }}">@endif
    <button class="rounded bg-slate-800 px-3 py-1.5 font-medium text-white hover:bg-slate-700">Apply</button>
    <a href="{{ $action }}" class="rounded border border-slate-300 px-3 py-1.5 text-slate-600 hover:bg-slate-50">Clear</a>
    @if (request('batch'))<span class="text-xs text-slate-500">Showing one batch only.</span>@endif

    <span class="ml-auto flex items-center gap-2 text-xs">
        <span id="serpExtStatus" class="text-slate-500">Checking extension…</span>
        <button type="button" onclick="document.getElementById('serpExtHelp').showModal()" class="text-sky-700 hover:underline">How?</button>
    </span>
</form>

<dialog id="serpExtHelp" class="m-auto w-full max-w-lg rounded-lg p-0">
    <div class="space-y-3 p-5 text-sm text-slate-700">
        <h2 class="text-base font-semibold text-slate-900">The SERP Scrapper extension (v{{ $serpMin }} or newer)</h2>
        <ol class="list-decimal space-y-1 pl-5">
            <li>Searching runs in Chrome, through the SERP Scrapper extension. Get its folder from the person who manages the extension.</li>
            <li>Open <code>chrome://extensions</code> and turn on <b>Developer mode</b> (top right).</li>
            <li>Updating: press <b>Remove</b> on the old "SERP Scrapper" card.</li>
            <li>Press <b>Load unpacked</b> and pick the folder that has <code>manifest.json</code> in it.</li>
            <li>Reload this page: it should say <b>Extension v{{ $serpMin }} ✓</b> or newer.</li>
        </ol>
        <p class="text-xs text-slate-500">Keep this page open while it searches.</p>
        <div class="text-right"><button type="button" onclick="this.closest('dialog').close()" class="rounded border border-slate-300 px-4 py-1.5 hover:bg-slate-50">Close</button></div>
    </div>
</dialog>
<script>
    // Asks the extension its version (GET_VERSION); none, or older than the minimum, is "out of date".
    document.addEventListener('DOMContentLoaded', () => {
        const MIN = @json($serpMin);
        const older = (a, b) => {
            const pa = String(a).split('.').map(Number), pb = String(b).split('.').map(Number);
            for (let i = 0; i < Math.max(pa.length, pb.length); i++) if ((pa[i] || 0) !== (pb[i] || 0)) return (pa[i] || 0) < (pb[i] || 0);
            return false;
        };
        const show = (text, cls) => { const el = document.getElementById('serpExtStatus'); el.textContent = text; el.className = cls; };
        if (typeof chrome === 'undefined' || !chrome.runtime || !chrome.runtime.sendMessage) { show('Extension not found (use Chrome)', 'font-medium text-red-700'); return; }
        extSend({ type: 'GET_VERSION' }, (res) => {
            void (chrome.runtime && chrome.runtime.lastError);
            if (!res) { show('Extension not installed', 'font-medium text-red-700'); return; }
            if (!res.version || older(res.version, MIN)) { show('Extension ' + (res.version ? 'v' + res.version : 'too old') + ' is out of date: update it', 'font-semibold text-amber-700'); return; }
            show('Extension v' + res.version + ' ✓', 'font-medium text-emerald-700');
        });
    });
</script>
