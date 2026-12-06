@extends('layouts.app')

@section('title', 'Analyzer')

@section('content')
@php($filters = request()->only(['q', 'date_from', 'date_to', 'run', 'member', 'per_page']))
<div class="mb-4 flex flex-wrap items-center justify-between gap-3">
    <h1 class="text-xl font-semibold">Analyzer</h1>
    <a href="{{ route('analyzer.kpi') }}" class="text-sm text-sky-700 underline">Analyzer KPI</a>
</div>

@foreach ($setup as $problem)
    <p class="mb-3 rounded border border-amber-200 bg-amber-50 px-3 py-2 text-sm text-amber-800">{{ $problem }}</p>
@endforeach
@if ($errors->any())
    <p class="mb-4 rounded border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-700" role="alert">{{ $errors->first() }}</p>
@endif

<div class="mb-4 grid gap-3 sm:grid-cols-3">
    @foreach ($stats as $label => [$today, $month, $all])
        <div class="rounded-lg border border-slate-200 bg-white p-3 text-sm">
            <div class="text-xs uppercase text-slate-500">{{ $label }}</div>
            <div class="mt-1 flex gap-4">
                <span><b class="text-xl text-slate-900">{{ number_format($today) }}</b> <span class="text-xs text-slate-500">today</span></span>
                <span><b class="text-xl text-slate-900">{{ number_format($month) }}</b> <span class="text-xs text-slate-500">this month</span></span>
                <span><b class="text-xl text-slate-900">{{ number_format($all) }}</b> <span class="text-xs text-slate-500">in all</span></span>
            </div>
        </div>
    @endforeach
</div>

<div class="mb-4 grid gap-3 text-sm lg:grid-cols-3">
    <details class="rounded-lg border border-slate-200 bg-white p-4">
        <summary class="cursor-pointer font-medium">Paste websites to check</summary>
        <form method="POST" action="{{ route('analyzer.store') }}" class="mt-3">
            @csrf
            <textarea name="domains" rows="4" required aria-label="Websites to check, one per line" class="w-full rounded border border-slate-300 px-3 py-2"></textarea>
            <button class="mt-2 rounded bg-sky-700 px-3 py-1.5 font-medium text-white">Add</button>
        </form>
    </details>
    <details class="rounded-lg border border-slate-200 bg-white p-4">
        <summary class="cursor-pointer font-medium">Check by List</summary>
        <form method="POST" action="{{ route('analyzer.check') }}" class="mt-3">
            @csrf
            <p class="mb-1 text-xs text-slate-500">Shows where each website stands. Nothing is changed.</p>
            <textarea name="domains" rows="4" required aria-label="Websites to look up, one per line" class="w-full rounded border border-slate-300 px-3 py-2"></textarea>
            <button class="mt-2 rounded border border-slate-300 bg-white px-3 py-1.5 font-medium">Check</button>
        </form>
    </details>
    <details class="rounded-lg border border-slate-200 bg-white p-4" @if ($errors->has('file')) open @endif>
        <summary class="cursor-pointer font-medium">Update by CSV</summary>
        <form method="POST" action="{{ route('analyzer.csv') }}" enctype="multipart/form-data" class="mt-3">
            @csrf
            <p class="mb-1 text-xs text-slate-500">First row: the column names. <b>Domain</b> is needed; any of Email, Phone, Company, Facebook, LinkedIn, YouTube, Contact Form fill those fields. An email moves a "No email" website to "Ready to add". New websites are not added: paste them instead.</p>
            <input type="file" name="file" accept=".csv,text/csv" required class="block w-full text-sm">
            <button class="mt-2 rounded border border-slate-300 bg-white px-3 py-1.5 font-medium">Upload</button>
        </form>
    </details>
</div>

<form method="GET" action="{{ route('analyzer.index') }}" class="mb-3 flex flex-wrap items-end gap-3 rounded-lg border border-slate-200 bg-white p-4 text-sm">
    <input type="hidden" name="status" value="{{ $status }}">
    @if (request('run'))<input type="hidden" name="run" value="{{ request('run') }}">@endif
    <label class="block">Website, email or company
        <input type="search" name="q" value="{{ request('q') }}" class="mt-1 block rounded border border-slate-300 px-2 py-1.5">
    </label>
    <label class="block">Found from
        <input type="date" name="date_from" value="{{ request('date_from') }}" class="mt-1 block rounded border border-slate-300 px-2 py-1.5">
    </label>
    <label class="block">to
        <input type="date" name="date_to" value="{{ request('date_to') }}" class="mt-1 block rounded border border-slate-300 px-2 py-1.5">
    </label>
    <label class="block">Found by
        <select name="member" class="mt-1 block rounded border border-slate-300 px-2 py-1.5">
            <option value="">Everyone</option>
            @foreach ($users as $u)<option value="{{ $u->id }}" @selected((string) request('member') === (string) $u->id)>{{ $u->name }}</option>@endforeach
        </select>
    </label>
    <label class="block">Rows
        <select name="per_page" class="mt-1 block rounded border border-slate-300 px-2 py-1.5">
            @foreach ($pageSizes as $n)<option value="{{ $n }}" @selected((int) request('per_page', 50) === $n)>{{ $n }}</option>@endforeach
        </select>
    </label>
    <button class="rounded bg-slate-800 px-3 py-1.5 font-medium text-white hover:bg-slate-700">Apply</button>
    <a href="{{ route('analyzer.index', ['status' => $status]) }}" class="rounded border border-slate-300 px-3 py-1.5 text-slate-600 hover:bg-slate-50">Clear</a>
    @if (request('run'))<span class="text-xs text-slate-500">Showing one keyword search only.</span>@endif
</form>

<nav class="mb-3 flex flex-wrap gap-1 border-b border-slate-200 text-sm" aria-label="Website status">
    @foreach (\App\Models\Site::STATUSES as $key => $label)
        <a href="{{ route('analyzer.index', $filters + ['status' => $key]) }}" @if ($status === $key) aria-current="page" @endif
           class="border-b-2 px-3 py-2 {{ $status === $key ? 'border-sky-700 font-medium text-sky-700' : 'border-transparent text-slate-600' }}">{{ $label }} ({{ $counts[$key] ?? 0 }})</a>
    @endforeach
</nav>

<form method="POST" action="{{ route('analyzer.bulk') }}" id="siteBulk">
    @csrf
    @foreach ($filters as $name => $value)<input type="hidden" name="{{ $name }}" value="{{ $value }}">@endforeach
    <input type="hidden" name="status" value="{{ $status }}">
    <input type="hidden" name="all" value="0" id="siteAll">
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
            <span class="flex items-center gap-1">
                <input name="reason" maxlength="190" placeholder="Reason (optional)" aria-label="Reason for blocking" class="w-40 rounded border border-slate-300 px-2 py-1">
                <button name="action" value="block" class="rounded border border-slate-300 bg-white px-3 py-1.5" onclick="return confirm('Block the ticked websites? They are never added again.')">Block website</button>
            </span>
        @endif
        <button type="button" onclick="copyDomains(this)" class="rounded border border-slate-300 bg-white px-3 py-1.5" title="Copies the ticked websites, or every website on this page when none is ticked.">Copy websites</button>
    </div>
    <p id="siteAllNote" class="mb-2 hidden rounded bg-sky-50 px-3 py-2 text-sm text-sky-900">
        <span id="siteAllPage">All {{ $sites->count() }} on this page are ticked.
        @if ($sites->total() > $sites->count())
            <button type="button" class="font-medium underline" onclick="selectAllFiltered(true)">Tick all {{ number_format(min($sites->total(), $allLimit)) }} that these filters show</button>@if ($sites->total() > $allLimit) (at most {{ number_format($allLimit) }} at a time)@endif
        @endif</span>
        <span id="siteAllEvery" class="hidden">Every website these filters show in this tab is selected ({{ number_format(min($sites->total(), $allLimit)) }}).</span>
    </p>

    <div class="overflow-x-auto rounded-lg border border-slate-200 bg-white">
        <table class="w-full text-left text-sm">
            <thead class="text-slate-500"><tr>
                <th class="w-8 px-3 py-2"><input type="checkbox" id="siteAllBox" aria-label="Select all on this page" onclick="tickPage(this.checked)"></th>
                <th class="px-3 py-2">Website</th><th class="px-3 py-2">Email</th><th class="px-3 py-2">Phone</th><th class="px-3 py-2">Social and form</th>
                <th class="px-3 py-2">{{ $status === 'kept' ? 'Company in the greeting' : 'Note' }}</th><th class="px-3 py-2">Words found</th><th class="px-3 py-2">Keyword</th><th class="px-3 py-2">Found</th><th class="px-3 py-2"></th>
            </tr></thead>
            <tbody>
            @forelse ($sites as $site)
                <tr class="border-t border-slate-100 align-top">
                    <td class="px-3 py-2"><input type="checkbox" name="ids[]" value="{{ $site->id }}" data-domain="{{ $site->domain }}" aria-label="Select {{ $site->domain }}" onchange="tickRow()"></td>
                    <td class="px-3 py-2"><a href="https://{{ $site->domain }}" target="_blank" rel="noopener noreferrer" class="text-sky-700 underline">{{ $site->domain }}</a></td>
                    <td class="px-3 py-2">{{ $site->email ?? '—' }}</td>
                    <td class="px-3 py-2 text-xs">{{ $site->phone ?? '—' }}</td>
                    <td class="whitespace-nowrap px-3 py-2 text-xs">
                        @foreach (['facebook' => 'Facebook', 'linkedin' => 'LinkedIn', 'youtube' => 'YouTube', 'contact_form' => 'Form'] as $field => $label)
                            @if ($site->$field)
                                @if (str_starts_with($site->$field, 'http'))<a href="{{ $site->$field }}" target="_blank" rel="noopener noreferrer" class="mr-1 text-sky-700 underline">{{ $label }}</a>@else<span class="mr-1">{{ $label }}</span>@endif
                            @endif
                        @endforeach
                    </td>
                    <td class="px-3 py-2">
                        @if ($status === 'kept')
                            <input name="company[{{ $site->id }}]" value="{{ $site->companyGuess() }}" maxlength="150" aria-label="Company name for {{ $site->domain }}" class="w-full rounded border border-slate-300 px-2 py-1">
                        @else
                            {{ $site->note }}
                        @endif
                    </td>
                    <td class="px-3 py-2">{{ $site->matched_words }}</td>
                    <td class="px-3 py-2">{{ $site->keyword?->keyword ?? '—' }}</td>
                    <td class="whitespace-nowrap px-3 py-2 text-xs">{{ $site->created_at->format('j M Y') }}@if ($site->user)<span class="block text-slate-500">by {{ $site->user->name }}</span>@endif</td>
                    <td class="px-3 py-2">
                        @if ($status !== 'added')
                            <button type="button" onclick="editSite(this)" data-site="{{ json_encode($site->only(['id', 'domain', 'email', 'phone', 'facebook', 'linkedin', 'youtube', 'contact_form', 'note']) + ['company' => $site->companyGuess()]) }}"
                                    class="rounded border border-slate-300 bg-white px-2 py-1 text-xs">{{ $site->email ? 'Edit or add' : 'Edit' }}</button>
                        @endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="10" class="px-3 py-6 text-center text-slate-500">Nothing here.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
</form>
<div class="mt-3">{{ $sites->links() }}</div>

<dialog id="siteEdit" class="m-auto w-full max-w-lg rounded-lg p-0">
    <form method="POST" id="siteEditForm" class="space-y-3 p-5 text-sm">
        @csrf @method('PATCH')
        <h2 class="text-base font-semibold" id="siteEditTitle"></h2>
        <div class="grid gap-3 sm:grid-cols-2">
            @foreach (['email' => 'Email', 'company' => 'Company in the greeting', 'phone' => 'Phone', 'contact_form' => 'Contact form page', 'facebook' => 'Facebook', 'linkedin' => 'LinkedIn', 'youtube' => 'YouTube', 'note' => 'Note'] as $field => $label)
                <label class="block">{{ $label }}<input name="{{ $field }}" data-field="{{ $field }}" @if ($field === 'email') type="email" @endif class="mt-1 w-full rounded border border-slate-300 px-2 py-1.5"></label>
            @endforeach
            <label class="block">Department (when adding)
                <select name="department_id" class="mt-1 w-full rounded border border-slate-300 px-2 py-1.5">
                    <option value="">None (General emails)</option>
                    @foreach ($departments as $d)<option value="{{ $d->id }}">{{ $d->name }}</option>@endforeach
                </select>
            </label>
        </div>
        <div class="flex justify-end gap-2">
            <button type="button" onclick="this.closest('dialog').close()" class="rounded border border-slate-300 px-3 py-1.5">Cancel</button>
            <button class="rounded border border-slate-300 bg-white px-3 py-1.5 font-medium">Save</button>
            <button name="add" value="1" class="rounded bg-sky-700 px-3 py-1.5 font-medium text-white" onclick="return confirm('Save and add this website to Leads? Its emails start going out.')">Save and add to Leads</button>
        </div>
    </form>
</dialog>

<script>
    const SITE_UPDATE_URL = @json(route('analyzer.update', '__ID__'));
    const pageBoxes = () => Array.from(document.querySelectorAll('#siteBulk tbody input[type=checkbox]'));

    function tickPage(on) {
        pageBoxes().forEach(c => { c.checked = on; });
        document.getElementById('siteAllNote').classList.toggle('hidden', !on);
        selectAllFiltered(false);
    }

    // Bulk actions then work on every website the filters show, not only the ticked ones.
    function selectAllFiltered(on) {
        document.getElementById('siteAll').value = on ? '1' : '0';
        document.getElementById('siteAllPage').classList.toggle('hidden', on);
        document.getElementById('siteAllEvery').classList.toggle('hidden', !on);
    }

    function tickRow() {
        document.getElementById('siteAllBox').checked = false;
        document.getElementById('siteAllNote').classList.add('hidden');
        selectAllFiltered(false);
    }

    function copyDomains(btn) {
        const ticked = pageBoxes().filter(c => c.checked);
        const list = (ticked.length ? ticked : pageBoxes()).map(c => c.dataset.domain).join('\n');
        navigator.clipboard.writeText(list).then(() => { btn.textContent = 'Copied ' + list.split('\n').filter(Boolean).length; setTimeout(() => { btn.textContent = 'Copy websites'; }, 2000); });
    }

    function editSite(btn) {
        const site = JSON.parse(btn.dataset.site);
        const form = document.getElementById('siteEditForm');
        form.action = SITE_UPDATE_URL.replace('__ID__', site.id);
        document.getElementById('siteEditTitle').textContent = site.domain;
        form.querySelectorAll('[data-field]').forEach(input => { input.value = site[input.dataset.field] || ''; });
        document.getElementById('siteEdit').showModal();
    }
</script>
@endsection
