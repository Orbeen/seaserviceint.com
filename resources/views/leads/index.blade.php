@extends('layouts.app')

@section('title', 'Leads')

@section('content')
@php($input = 'w-full rounded border border-slate-300 px-2 py-1.5 text-sm')
@php($addOpen = $errors->hasAny(['vessel', 'eta', 'company', 'country', 'contacts', 'contacts.*']) || $errors->has('contacts.0.email'))
<div class="mb-4 flex flex-wrap items-center gap-3">
    <h1 class="text-xl font-semibold">Leads</h1>
    <button type="button" data-email class="rounded border border-sky-700 px-3 py-1 text-sm font-medium text-sky-700 hover:bg-sky-50">Custom email</button>
    <ul class="ml-auto flex flex-wrap gap-2 text-xs" aria-label="Mailboxes">
        @foreach ($mailboxes as $mb)
            <li @class(['flex items-center gap-1 rounded-full border px-2 py-0.5',
                'border-emerald-200 bg-emerald-50 text-emerald-800' => $mb->isConnected(),
                'border-amber-200 bg-amber-50 text-amber-800' => ! $mb->isConnected()])>
                <span aria-hidden="true" @class(['h-1.5 w-1.5 rounded-full', 'bg-emerald-500' => $mb->isConnected(), 'bg-amber-500' => ! $mb->isConnected()])></span>
                {{ $mb->label() }} {{ $mb->isConnected() ? 'connected' : 'not connected' }}
            </li>
        @endforeach
    </ul>
</div>

<nav class="mb-4 flex gap-1 border-b border-slate-200 text-sm" aria-label="Leads view">
    @foreach (['vessels' => 'Vessels', 'companies' => 'Companies and departments'] as $key => $label)
        <a href="{{ route('leads.index', array_filter(['view' => $key === 'companies' ? 'companies' : null] + request()->only('phase', 'q', 'status', 'department'))) }}"
           @class(['-mb-px border-b-2 px-3 py-2', 'border-sky-700 font-medium text-sky-800' => $view === $key, 'border-transparent text-slate-600 hover:text-slate-900' => $view !== $key])
           @if ($view === $key) aria-current="page" @endif>{{ $label }}</a>
    @endforeach
</nav>

@if ($errors->any())
    <ul class="mb-4 rounded border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-700" role="alert">
        @foreach ($errors->all() as $error) <li>{{ $error }}</li> @endforeach
    </ul>
@endif

@unless ($phase === 2)
<div class="mb-6 grid items-start gap-4 lg:grid-cols-2">
    <details class="rounded-lg border border-slate-200 bg-white p-4" @if ($addOpen || old('vessel')) open @endif>
        <summary class="cursor-pointer font-medium">Add a vessel</summary>
        <form method="POST" action="{{ route('vessels.store') }}" class="mt-3 space-y-3">
            @csrf
            <div class="grid gap-3 sm:grid-cols-2">
                <div><label for="v_vessel" class="mb-1 block text-sm">Vessel <span class="text-red-600">*</span></label>
                    <input id="v_vessel" name="vessel" value="{{ old('vessel') }}" maxlength="150" required class="{{ $input }}"></div>
                <div><label for="v_eta" class="mb-1 block text-sm">ETA (Bangladesh time) <span class="text-red-600">*</span></label>
                    <input id="v_eta" name="eta" type="datetime-local" value="{{ old('eta') }}" min="{{ today()->format('Y-m-d\TH:i') }}" required class="{{ $input }}"></div>
                <div><label for="v_company" class="mb-1 block text-sm">Company</label>
                    <input id="v_company" name="company" value="{{ old('company') }}" maxlength="150" class="{{ $input }}"></div>
                <div><label for="v_country" class="mb-1 block text-sm">Country</label>
                    <input id="v_country" name="country" value="{{ old('country') }}" maxlength="100" class="{{ $input }}"></div>
            </div>
            <fieldset>
                <legend class="mb-1 text-sm font-medium">Contacts <span class="font-normal text-slate-500">(each needs an email or a phone number)</span></legend>
                <div id="contact_rows" class="space-y-2">
                    @foreach (old('contacts', [[]]) as $i => $c)
                        <div class="grid gap-2 sm:grid-cols-4" data-contact>
                            <input name="contacts[{{ $i }}][email]" value="{{ $c['email'] ?? '' }}" type="email" placeholder="Email" aria-label="Email" class="{{ $input }}">
                            <input name="contacts[{{ $i }}][phone]" value="{{ $c['phone'] ?? '' }}" placeholder="Phone" aria-label="Phone" maxlength="1000" class="{{ $input }}">
                            <input name="contacts[{{ $i }}][name]" value="{{ $c['name'] ?? '' }}" placeholder="Contact person" aria-label="Contact person" maxlength="100" class="{{ $input }}">
                            <select name="contacts[{{ $i }}][department_id]" aria-label="Department" class="{{ $input }}">
                                <option value="">General</option>
                                @foreach ($departments as $dept)
                                    <option value="{{ $dept->id }}" @selected((string) ($c['department_id'] ?? '') === (string) $dept->id)>{{ $dept->name }}</option>
                                @endforeach
                            </select>
                        </div>
                    @endforeach
                </div>
                <button type="button" id="contact_add" class="mt-2 rounded border border-slate-300 px-3 py-1 text-sm hover:bg-slate-100">+ Another contact</button>
            </fieldset>
            <button class="rounded bg-sky-700 px-4 py-2 text-sm font-medium text-white hover:bg-sky-800">Add vessel and start emails</button>
            <p class="text-xs text-slate-500">Each address gets its department's emails (General when the department has none of its own): one every 2 days from the day it is added through the ETA day, then nothing more. After email 3, emails 2 and 3 take turns. One address gets at most one email a day.</p>
        </form>
    </details>

    <details class="rounded-lg border border-slate-200 bg-white p-4" @if (old('text')) open @endif>
        <summary class="cursor-pointer font-medium">Upload a sheet</summary>
        <form method="POST" action="{{ route('leads.import') }}" enctype="multipart/form-data" class="mt-3 space-y-3">
            @csrf
            <p class="text-sm text-slate-600">In Google Sheets: File &rarr; Download &rarr; Comma-separated values (.csv), then choose that file here. Or copy the rows <strong>with the title row</strong> and paste them below.
                <a href="{{ route('leads.template') }}" class="text-sky-700 underline">Download the sample sheet</a>.</p>
            <div><label for="sheet" class="mb-1 block text-sm">CSV file</label>
                <input id="sheet" name="sheet" type="file" accept=".csv,text/csv,text/plain" class="block w-full text-sm"></div>
            <div><label for="sheet_text" class="mb-1 block text-sm">or paste rows</label>
                <textarea id="sheet_text" name="text" rows="4" class="{{ $input }} font-mono">{{ old('text') }}</textarea></div>
            <button class="rounded bg-sky-700 px-4 py-2 text-sm font-medium text-white hover:bg-sky-800">Check the sheet</button>
            <p class="text-xs text-slate-500">Nothing is saved yet: the next page shows what would be added and what is left out.</p>
        </form>
    </details>
</div>
<script>
    // "+ Another contact" copies the first contact row, emptied, with the next index in its field names.
    document.getElementById('contact_add').addEventListener('click', () => {
        const rows = document.getElementById('contact_rows'), row = rows.querySelector('[data-contact]').cloneNode(true);
        const n = rows.querySelectorAll('[data-contact]').length;
        row.querySelectorAll('[name]').forEach(el => { el.name = el.name.replace(/\[\d+\]/, `[${n}]`); el.value = ''; });
        rows.append(row);
        row.querySelector('input').focus();
    });
</script>
@endunless

<form method="GET" class="mb-3 flex flex-wrap items-end gap-2 text-sm">
    @if (request('status')) <input type="hidden" name="status" value="{{ request('status') }}"> @endif
    @if (request('department')) <input type="hidden" name="department" value="{{ request('department') }}"> @endif
    @if ($phase) <input type="hidden" name="phase" value="{{ $phase }}"> @endif
    @if ($view === 'companies') <input type="hidden" name="view" value="companies"> @endif
    <div><label for="q" class="mb-1 block text-xs text-slate-600">Search vessel, company or email</label>
        <input id="q" name="q" value="{{ request('q') }}" class="w-64 rounded border border-slate-300 px-2 py-1"></div>
    <div><label for="eta_filter" class="mb-1 block text-xs text-slate-600">ETA</label>
        <select id="eta_filter" name="eta" class="rounded border border-slate-300 px-2 py-1">
            <option value="">Today and later</option>
            <option value="week" @selected($eta === 'week')>Next 7 days</option>
            <option value="passed" @selected($eta === 'passed')>Passed</option>
            <option value="all" @selected($eta === 'all')>All</option>
        </select></div>
    <button class="rounded border border-slate-300 bg-white px-3 py-1 hover:bg-slate-100">Show</button>
</form>

<div class="flex flex-wrap items-start justify-between gap-2">
    @include('partials.department-filter')
    <form id="export_form" method="GET" action="{{ route('leads.export') }}" class="mb-3 flex flex-wrap items-center gap-2 text-sm">
        <button id="export_selected" disabled class="rounded border border-slate-300 bg-white px-3 py-1 hover:bg-slate-100 disabled:cursor-not-allowed disabled:opacity-50">Export selected</button>
        <span id="export_count" class="text-xs text-slate-500">Tick contacts below to export them.</span>
        <a href="{{ route('leads.export', request()->only('status', 'department', 'phase')) }}" class="text-xs text-sky-700 underline">or export all shown</a>
    </form>
</div>

<nav class="mb-3 flex flex-wrap gap-2 text-sm" aria-label="Filter by phase">
    @php($keepPhase = array_filter(request()->only('department', 'q', 'eta', 'status', 'view')))
    @foreach ([null => 'Both phases'] + \App\Models\Lead::PHASES as $p => $label)
        <a href="{{ route('leads.index', ($p ? ['phase' => $p] : []) + $keepPhase) }}" @class(['rounded px-3 py-1', 'bg-slate-800 text-white' => $phase === ($p ?: null), 'bg-white border border-slate-200' => $phase !== ($p ?: null)]) @if ($phase === ($p ?: null)) aria-current="page" @endif>{{ $label }}</a>
    @endforeach
</nav>

<nav class="mb-3 flex flex-wrap gap-2 text-sm" aria-label="Filter by status">
    @php($keep = array_filter(request()->only('department', 'q', 'eta', 'phase', 'view')))
    <a href="{{ route('leads.index', $keep) }}" @class(['rounded-full px-3 py-1', 'bg-sky-700 text-white' => ! $status, 'bg-white border border-slate-200' => $status])>All</a>
    @foreach (array_filter(\App\Enums\LeadStatus::cases(), fn ($c) => $c !== \App\Enums\LeadStatus::Manual) as $case)
        <a href="{{ route('leads.index', ['status' => $case->value] + $keep) }}" @class(['rounded-full px-3 py-1', 'bg-sky-700 text-white' => $status === $case, 'bg-white border border-slate-200' => $status !== $case])>{{ $case->label() }}</a>
    @endforeach
</nav>

@if ($bounced > 0)
    <form method="POST" action="{{ route('leads.destroyBounced') }}" class="mb-3"
          onsubmit="return confirm(@js('Delete all '.$bounced.' bounced leads and their emails? This cannot be undone.'))">
        @csrf
        @method('DELETE')
        <input type="hidden" name="department" value="{{ request('department') }}">
        <button class="rounded border border-red-200 bg-white px-3 py-1 text-sm text-red-700 hover:bg-red-50">Delete all {{ $bounced }} bounced</button>
    </form>
@endif

{{-- Phase 2 leads never have a vessel. One row per arrival, its contacts in one column per department (role); the row opens to every detail and action. --}}
@if ($phase !== 2 && $view === 'vessels')
@php($roles = $calls->getCollection()->flatMap->leads->map->department->unique(fn ($d) => $d?->id ?? 0)->sortBy(fn ($d) => $d?->id ?? PHP_INT_MAX)->values())
<div class="overflow-x-auto rounded-lg border border-slate-200 bg-white">
    <table class="w-full min-w-[52rem] table-fixed text-left text-sm">
        <colgroup><col class="w-44">@foreach ($roles as $role)<col>@endforeach<col class="w-32"></colgroup>
        <thead class="bg-slate-50 text-xs text-slate-600">
            <tr><th class="px-3 py-2 font-medium">Vessel · ETA</th>@foreach ($roles as $role)<th class="px-3 py-2 font-medium">{{ $role?->name ?? 'General' }}</th>@endforeach<th class="px-3 py-2 font-medium">Contacts</th></tr>
        </thead>
@forelse ($calls as $call)
    @php($days = (int) today()->diffInDays($call->eta->copy()->startOfDay(), false))
    @php($visit = $visits[$call->id] ?? 1)
    @php($opened = request('q') && $calls->count() <= 3)
        <tbody data-call class="border-t border-slate-200">
            <tr data-row class="cursor-pointer align-top hover:bg-slate-50">
                <td class="px-3 py-2">
                    <button type="button" data-toggle aria-expanded="{{ $opened ? 'true' : 'false' }}" aria-controls="call_{{ $call->id }}" class="flex items-start gap-1 text-left font-medium">
                        <span aria-hidden="true" data-chevron class="text-slate-400">{{ $opened ? '▾' : '▸' }}</span><span>{{ $call->vessel }}</span>
                    </button>
                    @if ($visit > 1)<span class="ml-4 rounded-full bg-violet-50 px-2 py-0.5 text-xs text-violet-800">{{ $visit }}{{ [2 => 'nd', 3 => 'rd'][$visit] ?? 'th' }} time</span>@endif
                    <span class="mt-0.5 block pl-4 text-xs text-slate-600">ETA {{ $call->eta->format('D j M, H:i') }}</span>
                    <span @class(['block pl-4 text-xs', 'text-red-700' => $days < 0, 'text-amber-700' => $days >= 0 && $days <= 2, 'text-slate-500' => $days > 2])>{{ $days < 0 ? 'passed' : ($days === 0 ? 'today' : "in {$days} ".Str::plural('day', $days)) }}</span>
                </td>
                @foreach ($roles as $role)
                    <td class="px-3 py-2">
                        @foreach ($call->leads->filter(fn ($l) => (string) $l->department_id === (string) $role?->id) as $lead)
                            @include('leads._cell')
                        @endforeach
                    </td>
                @endforeach
                <td class="px-3 py-2 text-xs text-slate-600">
                    {{ $call->leads->countBy(fn ($l) => $l->status->label())->map(fn ($n, $label) => "{$n} ".mb_strtolower($label))->implode(', ') }}
                </td>
            </tr>
            <tr id="call_{{ $call->id }}" @if (! $opened) hidden @endif>
                <td colspan="{{ $roles->count() + 2 }}" class="border-t border-slate-100 bg-slate-50/60 p-0">
            <div class="flex flex-wrap items-center gap-3 px-4 py-2 text-xs text-slate-600">
                @if ($call->company)<span class="font-medium text-slate-700">{{ $call->company }}</span>@endif
                <label class="flex items-center gap-1"><input type="checkbox" data-tick-call aria-label="Tick every contact of {{ $call->vessel }}"> Tick all</label>
                @if ($call->country)<span>{{ $call->country }}</span>@endif
                @if ($call->listed_on)<span>Listed {{ $call->listed_on }}@if ($call->note), {{ $call->note }}@endif</span>@endif
                <form method="POST" action="{{ route('vessels.eta', $call) }}" class="ml-auto flex items-center gap-1">
                    @csrf
                    @method('PUT')
                    <label for="eta_{{ $call->id }}">Change ETA</label>
                    <input id="eta_{{ $call->id }}" name="eta" type="datetime-local" value="{{ $call->eta->format('Y-m-d\TH:i') }}" required class="rounded border border-slate-300 px-1 py-0.5">
                    <button class="rounded border border-slate-300 px-2 py-0.5 hover:bg-slate-100">Save</button>
                </form>
            </div>
            <div class="overflow-x-auto">
                <table class="w-full text-left text-sm">
                    <thead class="bg-slate-50 text-xs text-slate-600"><tr><th class="px-3 py-1.5"><span class="sr-only">Export</span></th><th class="px-3 py-1.5">Email / phone</th><th class="px-3 py-1.5">Contact</th><th class="px-3 py-1.5">Department</th><th class="px-3 py-1.5">Status</th><th class="px-3 py-1.5">Emails</th><th class="px-3 py-1.5"><span class="sr-only">Actions</span></th></tr></thead>
                    <tbody>@each('leads._contact', $call->leads, 'lead')</tbody>
                </table>
            </div>
                </td>
            </tr>
        </tbody>
@empty
        <tbody><tr><td colspan="{{ $roles->count() + 2 }}" class="px-3 py-6 text-center text-sm text-slate-500">No vessels here.</td></tr></tbody>
@endforelse
    </table>
</div>
<div class="mt-4">{{ $calls->links() }}</div>
@endif

@if ($view === 'companies')
<div class="overflow-x-auto rounded-lg border border-slate-200 bg-white">
    <table class="w-full min-w-[52rem] table-fixed text-left text-sm">
        <colgroup><col class="w-44"><col class="w-40"><col><col class="w-32"><col class="w-16"></colgroup>
        <thead class="bg-slate-50 text-xs text-slate-600"><tr><th class="px-3 py-2 font-medium">Company</th><th class="px-3 py-2 font-medium">Department · contact</th><th class="px-3 py-2 font-medium">Email · phone · status</th><th class="px-3 py-2 font-medium">Vessel · ETA</th><th class="px-3 py-2"><span class="sr-only">Edit</span></th></tr></thead>
        <tbody>
        @forelse ($companies as $i => $lead)
            @php($first = $i === 0 || $companies[$i - 1]->company !== $lead->company)
            <tr @class(['align-top', 'border-t border-slate-200' => $first])>
                <td class="px-3 py-1.5">@if ($first)<span class="block truncate font-medium" title="{{ $lead->company }}">{{ $lead->company ?? 'No company' }}</span>@if ($lead->country)<span class="block truncate text-xs text-slate-500">{{ $lead->country }}</span>@endif @if ($lead->company_imo)<span class="text-xs text-slate-500">IMO {{ $lead->company_imo }}</span>@endif @if ($lead->website)<a href="{{ $lead->website }}" rel="noopener noreferrer" target="_blank" class="block truncate text-xs text-sky-700 hover:underline">{{ preg_replace('#^https?://#', '', $lead->website) }}</a>@endif @endif</td>
                <td class="px-3 py-1.5"><span class="block truncate">{{ $lead->department?->name ?? 'General' }}</span>@if ($lead->department_label)<span class="block truncate text-xs text-slate-500" title="{{ $lead->department_label }}">{{ $lead->department_label }}</span>@endif @if ($lead->name)<span class="block truncate text-xs">{{ $lead->name }}</span>@endif</td>
                <td class="px-3 py-1.5">@include('leads._cell', ['bare' => true])</td>
                <td class="px-3 py-1.5 text-xs">@if ($lead->vesselCall)<span class="block truncate">{{ $lead->vesselCall->vessel }}</span><span class="text-slate-500">ETA {{ $lead->vesselCall->eta->format('j M') }}</span>@else<span class="text-slate-500">{{ $lead->vessel }}</span>@endif</td>
                <td class="px-3 py-1.5 text-right">@include('leads._edit_button')</td>
            </tr>
        @empty
            <tr><td colspan="5" class="px-3 py-6 text-center text-sm text-slate-500">No Dept Wise contacts here. Upload the Dept Wise Contact sheet with "Upload a sheet".</td></tr>
        @endforelse
        </tbody>
    </table>
</div>
<div class="mt-4">{{ $companies->links() }}</div>
@endif

@if ($others->isNotEmpty())
    <h2 class="mb-2 mt-6 font-medium">Contacts without a vessel <span class="text-sm font-normal text-slate-500">(custom emails and older leads)</span></h2>
    <div class="overflow-x-auto rounded-lg border border-slate-200 bg-white">
        <table class="w-full text-left text-sm">
            <thead class="bg-slate-50 text-xs text-slate-600"><tr><th class="px-3 py-1.5"><span class="sr-only">Export</span></th><th class="px-3 py-1.5">Email / phone</th><th class="px-3 py-1.5">Contact / company</th><th class="px-3 py-1.5">Department</th><th class="px-3 py-1.5">Status</th><th class="px-3 py-1.5">Emails</th><th class="px-3 py-1.5"><span class="sr-only">Actions</span></th></tr></thead>
            <tbody>@each('leads._contact', $others, 'lead')</tbody>
        </table>
    </div>
@endif
@php($connected = $mailboxes->filter->isConnected())
@php($emailOpen = $errors->hasAny(['to', 'subject', 'body', 'mailbox']) || old('subject') !== null)
<dialog id="email_dialog" aria-labelledby="email_title" class="m-auto w-full max-w-xl rounded-lg border border-slate-200 p-0 backdrop:bg-slate-900/40">
    <form method="POST" action="{{ route('emails.store') }}" class="space-y-3 p-4">
        @csrf
        <h2 id="email_title" class="font-medium">Custom email</h2>
        <p class="text-xs text-slate-500">One email, sent right away, with no follow-ups. A contact's sequence carries on as before. An unsubscribe line is added at the end.</p>
        @if ($connected->isEmpty())
            <p class="rounded border border-amber-200 bg-amber-50 px-3 py-2 text-sm text-amber-800">No mailbox is connected. Connect one in Settings first.</p>
        @endif
        <input type="hidden" name="lead_id" id="email_lead" value="{{ old('lead_id') }}">
        <div>
            <label for="email_to" class="mb-1 block text-sm">To <span id="email_to_help" class="text-xs text-slate-500">(pick a contact or type any address)</span></label>
            <input id="email_to" name="to" type="email" list="email_addresses" value="{{ old('to') }}" required maxlength="255" autocomplete="off" class="{{ $input }}">
            <datalist id="email_addresses">@foreach ($addresses as $address)<option value="{{ $address }}">@endforeach</datalist>
        </div>
        @if ($connected->count() > 1)
            <div>
                <label for="email_mailbox" class="mb-1 block text-sm">Send from</label>
                <select id="email_mailbox" name="mailbox" class="{{ $input }}">
                    @foreach ($connected as $mb)
                        <option value="{{ $mb->key }}" @selected(old('mailbox') === $mb->key)>{{ $mb->label() }} ({{ $mb->address }})</option>
                    @endforeach
                </select>
            </div>
        @endif
        <div>
            <label for="email_subject" class="mb-1 block text-sm">Subject</label>
            <input id="email_subject" name="subject" value="{{ old('subject') }}" required maxlength="200" class="{{ $input }}">
        </div>
        <div>
            <label for="email_body" class="mb-1 block text-sm">Text</label>
            <textarea id="email_body" name="body" rows="9" required maxlength="20000" class="{{ $input }} font-mono">{{ old('body') }}</textarea>
        </div>
        <div class="flex items-center gap-3">
            <button class="rounded bg-sky-700 px-4 py-2 text-sm font-medium text-white hover:bg-sky-800" @disabled($connected->isEmpty())>Send now</button>
            <button type="button" id="email_cancel" class="rounded border border-slate-300 px-3 py-2 text-sm hover:bg-slate-100">Cancel</button>
        </div>
    </form>
</dialog>
<script>
    // "Custom email" opens the popup empty; a contact's "Email" button opens it for that contact (the address is then fixed).
    (() => {
        const dialog = document.getElementById('email_dialog'), lead = document.getElementById('email_lead');
        const to = document.getElementById('email_to'), help = document.getElementById('email_to_help');
        const open = (leadId, address) => {
            lead.value = leadId;
            if (address !== null) to.value = address;
            to.readOnly = leadId !== '';
            help.hidden = leadId !== '';
            dialog.showModal();
            (leadId === '' && to.value === '' ? to : document.getElementById('email_subject')).focus();
        };
        document.querySelectorAll('[data-email]').forEach(b => b.addEventListener('click', () => open(b.dataset.email ?? '', b.dataset.to ?? '')));
        document.getElementById('email_cancel').addEventListener('click', () => dialog.close());
        if (@js($emailOpen)) open(lead.value, null); // a refused send comes back with what was typed
    })();
</script>
@php($contactErrors = $errors->getBag('contact'))
<dialog id="edit_dialog" aria-labelledby="edit_title" class="m-auto w-full max-w-lg rounded-lg border border-slate-200 p-0 backdrop:bg-slate-900/40">
    <form method="POST" id="edit_form" action="{{ old('_edit_url') }}" class="space-y-3 p-4">
        @csrf
        @method('PUT')
        <h2 id="edit_title" class="font-medium">Edit <span id="edit_who">{{ old('_edit_who') }}</span></h2>
        <p class="text-xs text-slate-500">The email address cannot change: the emails sent and the replies belong to it.</p>
        @if ($contactErrors->any())
            <ul class="rounded border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-700" role="alert">@foreach ($contactErrors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
        @endif
        <input type="hidden" name="_edit_url" id="edit_url" value="{{ old('_edit_url') }}">
        <input type="hidden" name="_edit_who" id="edit_who_in" value="{{ old('_edit_who') }}">
        <div class="grid gap-3 sm:grid-cols-2">
            <div><label for="edit_company" class="mb-1 block text-sm">Company</label><input id="edit_company" name="company" maxlength="150" value="{{ old('company') }}" class="{{ $input }}"></div>
            <div><label for="edit_company_imo" class="mb-1 block text-sm">Company IMO</label><input id="edit_company_imo" name="company_imo" inputmode="numeric" pattern="\d*" maxlength="20" value="{{ old('company_imo') }}" class="{{ $input }}"></div>
            <div><label for="edit_name" class="mb-1 block text-sm">Contact person</label><input id="edit_name" name="name" maxlength="100" value="{{ old('name') }}" class="{{ $input }}"></div>
            <div><label for="edit_phone" class="mb-1 block text-sm">Phone</label><input id="edit_phone" name="phone" maxlength="1000" value="{{ old('phone') }}" class="{{ $input }}"></div>
            <div><label for="edit_country" class="mb-1 block text-sm">Country</label><input id="edit_country" name="country" maxlength="100" value="{{ old('country') }}" class="{{ $input }}"></div>
        </div>
        <label class="flex items-center gap-2 text-sm"><input type="checkbox" id="edit_whatsapp" name="whatsapp" value="1" @checked(old('whatsapp'))> This phone number is on WhatsApp</label>
        <div><label for="edit_website" class="mb-1 block text-sm">Website</label><input id="edit_website" name="website" maxlength="255" placeholder="www.example.com" value="{{ old('website') }}" class="{{ $input }}"></div>
        <div><label for="edit_address" class="mb-1 block text-sm">Address</label><textarea id="edit_address" name="address" rows="2" maxlength="500" class="{{ $input }}">{{ old('address') }}</textarea></div>
        <div class="flex items-center gap-3">
            <button class="rounded bg-sky-700 px-4 py-2 text-sm font-medium text-white hover:bg-sky-800">Save</button>
            <button type="button" id="edit_cancel" class="rounded border border-slate-300 px-3 py-2 text-sm hover:bg-slate-100">Cancel</button>
        </div>
    </form>
</dialog>
<script>
    // A vessel row opens and closes its details; Copy puts an address on the clipboard; Edit fills the popup from the contact's data.
    (() => {
        const toggle = body => {
            const button = body.querySelector('[data-toggle]'), detail = document.getElementById(button.getAttribute('aria-controls'));
            detail.hidden = !detail.hidden;
            button.setAttribute('aria-expanded', String(!detail.hidden));
            button.querySelector('[data-chevron]').textContent = detail.hidden ? '▸' : '▾';
        };
        document.querySelectorAll('[data-row]').forEach(row => row.addEventListener('click', e => {
            if (e.target.closest('a, input, form') || (e.target.closest('button') && !e.target.closest('[data-toggle]'))) return;
            toggle(row.closest('[data-call]'));
        }));
        document.querySelectorAll('[data-copy]').forEach(b => b.addEventListener('click', async () => {
            try { await navigator.clipboard.writeText(b.dataset.copy); b.textContent = 'Copied'; } catch { b.textContent = 'Copy failed'; }
            setTimeout(() => b.textContent = 'Copy', 1500);
        }));
        const dialog = document.getElementById('edit_dialog'), form = document.getElementById('edit_form');
        document.querySelectorAll('[data-edit]').forEach(b => b.addEventListener('click', () => {
            const c = JSON.parse(b.dataset.edit);
            form.action = c.url;
            document.getElementById('edit_url').value = c.url;
            document.getElementById('edit_who').textContent = c.who ?? '';
            document.getElementById('edit_who_in').value = c.who ?? '';
            for (const f of ['company', 'company_imo', 'name', 'phone', 'country', 'website', 'address']) document.getElementById('edit_' + f).value = c[f] ?? '';
            document.getElementById('edit_whatsapp').checked = !!c.whatsapp;
            dialog.querySelector('[role=alert]')?.remove();
            dialog.showModal();
            document.getElementById('edit_company').focus();
        }));
        document.getElementById('edit_cancel').addEventListener('click', () => dialog.close());
        if (@js($contactErrors->any())) dialog.showModal(); // a refused save comes back with what was typed
    })();
</script>
<script>
    // "Export selected" is usable only with ticked contacts; "Tick all" ticks one vessel's contacts.
    (() => {
        const boxes = [...document.querySelectorAll('input[name="ids[]"]')];
        const button = document.getElementById('export_selected'), note = document.getElementById('export_count');
        const update = () => {
            const n = boxes.filter(b => b.checked).length;
            button.disabled = n === 0;
            note.textContent = n === 0 ? 'Tick contacts below to export them.' : `${n} ${n === 1 ? 'contact' : 'contacts'} ticked.`;
        };
        boxes.forEach(b => b.addEventListener('change', update));
        document.querySelectorAll('[data-tick-call]').forEach(all => all.addEventListener('change', () => {
            all.closest('[data-call]').querySelectorAll('input[name="ids[]"]').forEach(b => b.checked = all.checked);
            update();
        }));
        update();
    })();
</script>
@endsection
