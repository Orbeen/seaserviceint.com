@extends('layouts.app')

@section('title', 'Leads')

@section('content')
<h1 class="mb-4 text-xl font-semibold">Leads</h1>

<section class="mb-6 rounded-lg border border-slate-200 bg-white p-4">
    <div class="mb-3 flex flex-wrap items-center justify-between gap-2">
        <h2 class="font-medium">Add leads</h2>
        <ul class="flex flex-wrap gap-2 text-xs" aria-label="Mailboxes">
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

    <form method="POST" action="{{ route('leads.store') }}" id="leads_form">
        @csrf
        <p class="mb-2 text-sm text-slate-600">
            Type one lead per row, or copy rows from Excel or Google Sheets in this column order (email, company, contact person, vessel name, department, send from) and paste them into any <strong>Email</strong> cell: the rows fill in by themselves.
            @if ($departments->isEmpty())
                <a href="{{ route('settings.edit') }}" class="text-sky-700 underline">Add departments in Settings</a> to choose them here.
            @endif
        </p>

        {{-- The grid writes its rows into this field as tab-separated lines (one per row) on submit; the server checks them as before. --}}
        <textarea id="leads" name="leads" class="hidden" aria-hidden="true" tabindex="-1">{{ old('leads') }}</textarea>

        {{-- One choice for every row, e.g. a whole list for the Supply department. --}}
        <div class="mb-2 flex flex-wrap items-center gap-2 rounded border border-slate-200 bg-slate-50 px-3 py-2 text-sm">
            <span class="font-medium">Set for all rows:</span>
            <label for="all_department" class="sr-only">Department for all rows</label>
            <select id="all_department" class="rounded border border-slate-300 px-2 py-1">
                <option value="">Department…</option>
                @foreach ($departments as $dept)
                    <option value="{{ $dept->name }}">{{ $dept->name }}</option>
                @endforeach
                <option value="__none">— (no department)</option>
            </select>
            <label for="all_mailbox" class="sr-only">Send from for all rows</label>
            <select id="all_mailbox" class="rounded border border-slate-300 px-2 py-1">
                <option value="">Send from…</option>
                <option value="auto">Auto</option>
                @foreach ($mailboxes as $mb)
                    <option value="{{ $mb->key }}">{{ $mb->label() }}{{ $mb->isConnected() ? '' : ' (not connected)' }}</option>
                @endforeach
            </select>
            <button type="button" id="apply_all" class="rounded border border-slate-300 bg-white px-3 py-1 hover:bg-slate-100">Apply to all rows</button>
            <span id="apply_all_done" class="text-xs text-slate-500" aria-live="polite"></span>
        </div>

        <div class="mb-2 max-h-[28rem] overflow-auto rounded border border-slate-300">
            <table class="w-full border-collapse text-sm" id="leads_grid">
                <thead class="sticky top-0 z-10 bg-slate-100 text-left text-xs text-slate-600">
                    <tr>
                        <th class="w-10 border-b border-r border-slate-300 px-2 py-1.5 text-center font-medium">#</th>
                        <th class="border-b border-r border-slate-300 px-2 py-1.5 font-medium">Email <span class="text-red-600">*</span></th>
                        <th class="border-b border-r border-slate-300 px-2 py-1.5 font-medium">Company <span class="text-red-600">*</span></th>
                        <th class="border-b border-r border-slate-300 px-2 py-1.5 font-medium">Contact person</th>
                        <th class="border-b border-r border-slate-300 px-2 py-1.5 font-medium">Vessel name</th>
                        <th class="w-44 border-b border-r border-slate-300 px-2 py-1.5 font-medium">Department</th>
                        <th class="w-44 border-b border-r border-slate-300 px-2 py-1.5 font-medium">Send from</th>
                        <th class="w-10 border-b border-slate-300"><span class="sr-only">Remove</span></th>
                    </tr>
                </thead>
                <tbody></tbody>
            </table>
        </div>

        <template id="lead_row">
            <tr class="bg-white">
                <td class="border-b border-r border-slate-200 bg-slate-50 px-2 text-center text-xs text-slate-500" data-n></td>
                <td class="border-b border-r border-slate-200 p-0"><input data-col="email" type="text" inputmode="email" spellcheck="false" aria-label="Email" class="w-full border-0 bg-transparent px-2 py-1.5 focus:outline-2 focus:outline-sky-600"></td>
                <td class="border-b border-r border-slate-200 p-0"><input data-col="company" type="text" maxlength="150" aria-label="Company" class="w-full border-0 bg-transparent px-2 py-1.5 focus:outline-2 focus:outline-sky-600"></td>
                <td class="border-b border-r border-slate-200 p-0"><input data-col="name" type="text" maxlength="100" aria-label="Contact person" class="w-full border-0 bg-transparent px-2 py-1.5 focus:outline-2 focus:outline-sky-600"></td>
                <td class="border-b border-r border-slate-200 p-0"><input data-col="vessel" type="text" maxlength="150" aria-label="Vessel name" class="w-full border-0 bg-transparent px-2 py-1.5 focus:outline-2 focus:outline-sky-600"></td>
                <td class="border-b border-r border-slate-200 p-0">
                    <select data-col="department" aria-label="Department" class="w-full border-0 bg-transparent px-2 py-1.5 focus:outline-2 focus:outline-sky-600">
                        <option value="">—</option>
                        @foreach ($departments as $dept)
                            <option value="{{ $dept->name }}">{{ $dept->name }}</option>
                        @endforeach
                    </select>
                </td>
                <td class="border-b border-r border-slate-200 p-0">
                    <select data-col="mailbox" aria-label="Send from" class="w-full border-0 bg-transparent px-2 py-1.5 focus:outline-2 focus:outline-sky-600">
                        <option value="auto">Auto</option>
                        @foreach ($mailboxes as $mb)
                            <option value="{{ $mb->key }}">{{ $mb->label() }}{{ $mb->isConnected() ? '' : ' (not connected)' }}</option>
                        @endforeach
                    </select>
                </td>
                <td class="border-b border-slate-200 text-center">
                    <button type="button" data-remove class="rounded px-2 text-slate-400 hover:bg-red-50 hover:text-red-700" aria-label="Remove this row">&times;</button>
                </td>
            </tr>
        </template>

        <div class="mb-3 flex flex-wrap items-center gap-2 text-sm">
            <button type="button" data-add="1" class="rounded border border-slate-300 px-3 py-1 hover:bg-slate-100">+ Row</button>
            <button type="button" data-add="10" class="rounded border border-slate-300 px-3 py-1 hover:bg-slate-100">+ 10 rows</button>
            <button type="button" id="leads_clear" class="rounded border border-slate-300 px-3 py-1 hover:bg-slate-100">Clear</button>
            <span id="leads_count" class="ml-auto text-xs text-slate-600" aria-live="polite"></span>
        </div>

        @if ($errors->any())
            <div class="mb-3 rounded border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-700" role="alert">
                <p class="font-medium">Nothing was added. Fix the rows marked in red and press the button again:</p>
                <ul class="mt-1 list-disc pl-5" id="leads_errors">
                    @foreach ($errors->all() as $error) <li>{{ str_replace('Line ', 'Row ', $error) }}</li> @endforeach
                </ul>
            </div>
        @endif

        <div class="flex flex-wrap items-center gap-3">
            <label class="flex items-center gap-2 text-sm">
                <span>First email</span>
                <input type="datetime-local" name="start_at" value="{{ old('start_at') }}" min="{{ now()->format('Y-m-d\TH:i') }}"
                       class="rounded border border-slate-300 px-2 py-1.5 text-sm" aria-describedby="start_at_help">
            </label>
            <span id="start_at_help" class="text-xs text-slate-500">Bangladesh time. Leave empty to start now.</span>
            <button class="rounded bg-sky-700 px-4 py-2 font-medium text-white hover:bg-sky-800">Add leads and start emails</button>
            <span class="text-xs text-slate-500">Auto = the department's own mailbox (set in Settings), otherwise takes turns. Up to {{ \App\Leads\ImportLeads::MAX_LINES }} rows. All rows are checked first; if one has a problem, none are added.</span>
        </div>
    </form>
</section>
<script>
    (() => {
        const max = {{ \App\Leads\ImportLeads::MAX_LINES }};
        const form = document.getElementById('leads_form'), store = document.getElementById('leads');
        const body = document.querySelector('#leads_grid tbody'), tpl = document.getElementById('lead_row');
        const count = document.getElementById('leads_count');
        const cols = ['email', 'company', 'name', 'vessel', 'department', 'mailbox']; // as on screen and in a pasted spreadsheet
        const wire = ['email', 'company', 'department', 'mailbox', 'name', 'vessel']; // as the server reads a line
        const badRows = new Set([...document.querySelectorAll('#leads_errors li')]
            .map(li => (li.textContent.match(/^Row (\d+):/) || [])[1]).filter(Boolean).map(Number));

        const cell = (tr, col) => tr.querySelector(`[data-col="${col}"]`);
        // A select gets the option matching the text (ignoring case); an unknown department is kept, marked, so the server names it.
        const setSelect = (sel, text) => {
            const t = text.trim(), opt = [...sel.options].find(o => o.value.toLowerCase() === t.toLowerCase() || o.text.toLowerCase() === t.toLowerCase());
            if (opt || t === '') { sel.value = opt ? opt.value : sel.options[0].value; return; }
            sel.add(new Option(`⚠ ${t}`, t)); sel.value = t;
        };
        const fill = (tr, values, order = cols) => order.forEach((col, i) => {
            const v = (values[i] ?? '').replace(/^"(.*)"$/s, '$1').replace(/""/g, '"').trim();
            const el = cell(tr, col);
            el.tagName === 'SELECT' ? setSelect(el, col === 'mailbox' && v === '' ? 'auto' : v) : (el.value = v);
        });
        const addRows = (n, after = null) => {
            const made = [];
            for (let i = 0; i < n; i++) {
                const tr = tpl.content.firstElementChild.cloneNode(true);
                after ? after.after(tr) : body.append(tr);
                after = after ? tr : null;
                made.push(tr);
            }
            renumber();
            return made;
        };
        const filled = tr => cell(tr, 'email').value.trim() !== '' || cell(tr, 'company').value.trim() !== '';
        const renumber = () => {
            const rows = [...body.rows];
            rows.forEach((tr, i) => {
                tr.querySelector('[data-n]').textContent = i + 1;
                tr.classList.toggle('bg-red-50', badRows.has(i + 1));
            });
            const n = rows.filter(filled).length;
            count.textContent = n === 0 ? 'No leads yet.' : `${n} ${n === 1 ? 'lead' : 'leads'} ready` + (n > max ? ` — too many, at most ${max} at a time.` : '.');
            count.classList.toggle('text-red-700', n > max);
        };

        // Rows from an earlier, refused submit come back in the same places, so "Row 4" still points at row 4.
        const old = store.value.split(/\r\n|\r|\n/);
        while (old.length && old[old.length - 1].trim() === '') old.pop();
        old.forEach(line => fill(addRows(1)[0], line.split(line.includes('\t') ? '\t' : ','), wire));
        addRows(Math.max(5 - body.rows.length, 1));

        body.addEventListener('paste', e => {
            const text = e.clipboardData.getData('text/plain');
            if (!/[\t\n]/.test(text.trim()) || !e.target.matches('input')) return; // one value: normal paste
            e.preventDefault();
            let lines = text.replace(/\r\n|\r/g, '\n').split('\n');
            while (lines.length && lines[lines.length - 1].trim() === '') lines.pop();
            if (lines.length && /^\s*"?email"?\s*(\t|,|$)/i.test(lines[0])) lines.shift();
            let tr = e.target.closest('tr');
            const start = cols.indexOf(e.target.dataset.col);
            lines.forEach((line, i) => {
                if (i > 0) tr = tr.nextElementSibling ?? addRows(1)[0];
                const parts = line.split(line.includes('\t') ? '\t' : ',');
                const current = cols.map(c => cell(tr, c).value);
                parts.forEach((p, j) => { if (start + j < cols.length) current[start + j] = p; });
                fill(tr, current);
            });
            if (!tr.nextElementSibling) addRows(1);
            renumber();
        });
        body.addEventListener('input', renumber);
        body.addEventListener('change', renumber);
        body.addEventListener('click', e => {
            if (!e.target.matches('[data-remove]')) return;
            e.target.closest('tr').remove();
            badRows.clear(); // row numbers shifted; the server will check again
            if (!body.rows.length) addRows(1);
            renumber();
        });
        form.querySelectorAll('[data-add]').forEach(b => b.addEventListener('click', () => addRows(+b.dataset.add)));
        document.getElementById('apply_all').addEventListener('click', () => {
            const dept = document.getElementById('all_department').value, mb = document.getElementById('all_mailbox').value;
            [...body.rows].forEach(tr => {
                if (dept) setSelect(cell(tr, 'department'), dept === '__none' ? '' : dept);
                if (mb) setSelect(cell(tr, 'mailbox'), mb);
            });
            document.getElementById('apply_all_done').textContent = dept || mb ? `Set on all ${body.rows.length} rows.` : 'Choose a department or a mailbox first.';
        });
        document.getElementById('leads_clear').addEventListener('click', () => {
            if (![...body.rows].some(filled) || confirm('Clear all rows?')) { body.replaceChildren(); badRows.clear(); addRows(5); }
        });
        // Empty rows are sent as blank lines so the server's "Line N" matches row N here.
        form.addEventListener('submit', e => {
            const rows = [...body.rows];
            let last = rows.length;
            while (last && !filled(rows[last - 1])) last--;
            if (last === 0) { e.preventDefault(); count.textContent = 'Fill in at least one row.'; count.classList.add('text-red-700'); return; }
            store.value = rows.slice(0, last).map(tr => filled(tr) ? wire.map(c => cell(tr, c).value.replace(/\t/g, ' ').trim()).join('\t') : '').join('\n');
        });
    })();
</script>

<div class="flex flex-wrap items-start justify-between gap-2">
    @include('partials.department-filter')
    <form id="export_form" method="GET" action="{{ route('leads.export') }}" class="mb-3 flex flex-wrap items-center gap-2 text-sm">
        <button id="export_selected" disabled class="rounded border border-slate-300 bg-white px-3 py-1 hover:bg-slate-100 disabled:cursor-not-allowed disabled:opacity-50">Export selected</button>
        <span id="export_count" class="text-xs text-slate-500">Tick leads below to export them.</span>
        <a href="{{ route('leads.export', request()->only('status', 'department')) }}" class="text-xs text-sky-700 underline">or export all shown</a>
    </form>
</div>

<nav class="mb-3 flex flex-wrap gap-2 text-sm" aria-label="Filter by status">
    <a href="{{ route('leads.index', array_filter(['department' => request('department')])) }}" @class(['rounded-full px-3 py-1', 'bg-sky-700 text-white' => ! $status, 'bg-white border border-slate-200' => $status])>All</a>
    @foreach (\App\Enums\LeadStatus::cases() as $case)
        <a href="{{ route('leads.index', array_filter(['status' => $case->value, 'department' => request('department')])) }}" @class(['rounded-full px-3 py-1', 'bg-sky-700 text-white' => $status === $case, 'bg-white border border-slate-200' => $status !== $case])>{{ $case->label() }}</a>
    @endforeach
</nav>

@if ($status?->value === 'bounced' && $leads->total() > 0)
    <form method="POST" action="{{ route('leads.destroyBounced') }}" class="mb-3"
          onsubmit="return confirm(@js('Delete all '.$leads->total().' bounced leads and their emails? This cannot be undone.'))">
        @csrf
        @method('DELETE')
        <input type="hidden" name="department" value="{{ request('department') }}">
        <button class="rounded border border-red-200 bg-white px-3 py-1 text-sm text-red-700 hover:bg-red-50">Delete all {{ $leads->total() }} bounced</button>
    </form>
@endif

<div class="overflow-x-auto rounded-lg border border-slate-200 bg-white">
    <table class="w-full text-left text-sm">
        <thead class="border-b border-slate-200 bg-slate-50 text-slate-600">
            <tr><th class="w-8 px-3 py-2"><input type="checkbox" id="export_all" aria-label="Tick every lead on this page"></th><th class="px-3 py-2">Email</th><th class="px-3 py-2">Contact / vessel</th><th class="px-3 py-2">Company</th><th class="px-3 py-2">Department</th><th class="px-3 py-2">From</th><th class="px-3 py-2">Status</th><th class="px-3 py-2">Emails</th><th class="px-3 py-2">Added</th><th class="px-3 py-2"><span class="sr-only">Actions</span></th></tr>
        </thead>
        <tbody>
        @forelse ($leads as $lead)
            {{-- The next email only waits on time once the one before it was sent. --}}
            @php($next = $lead->messages->first(fn ($m) => $m->status->value === 'scheduled'
                && ($m->step === 1 || $lead->messages->firstWhere('step', $m->step - 1)?->status->value === 'sent')))
            @php($problems = $lead->messages->filter(fn ($m) => in_array($m->status->value, ['failed', 'unknown'], true)))
            <tr class="border-b border-slate-100 align-top">
                <td class="px-3 py-2"><input type="checkbox" name="ids[]" value="{{ $lead->id }}" form="export_form" aria-label="Export {{ $lead->email }}"></td>
                <td class="px-3 py-2"><a href="{{ route('leads.show', $lead) }}" class="text-sky-700 underline">{{ $lead->email }}</a><span class="block text-xs text-slate-500">See / edit emails</span></td>
                <td class="px-3 py-2">{{ $lead->name }}@if ($lead->vessel)<span class="block text-xs text-slate-500">{{ $lead->vessel }}</span>@endif</td>
                <td class="px-3 py-2">{{ $lead->company }}</td>
                <td class="px-3 py-2">{{ $lead->department?->name }}</td>
                <td class="px-3 py-2">{{ $lead->mailbox->label() }}</td>
                <td class="px-3 py-2">{{ $lead->status->label() }}</td>
                <td class="px-3 py-2">
                    @if ($lead->messages->isEmpty()) {{-- made by New email: no sequence --}}
                        One-off email
                    @else
                        {{ $lead->messages->where('status.value', 'sent')->count() }} of 3 sent
                    @endif
                    @if ($next && $lead->status->value === 'active')
                        <span class="block text-xs text-slate-500">Next: email {{ $next->step }}, {{ $next->due_at->format('j M, H:i') }}</span>
                    @endif
                    @foreach ($problems as $m)
                        <span class="mt-1 block text-xs {{ $m->status->value === 'unknown' ? 'text-amber-700' : 'text-red-700' }}">
                            Email {{ $m->step }} {{ $m->status->value === 'unknown' ? 'may have been sent' : 'not sent' }}: {{ $m->error }}
                        </span>
                        <span class="mt-1 block">@include('partials.problem-actions', ['m' => $m])</span>
                    @endforeach
                </td>
                <td class="px-3 py-2 whitespace-nowrap">{{ $lead->created_at->format('j M Y, H:i') }}</td>
                <td class="px-3 py-2">
                    @if ($lead->status->value === 'bounced')
                        <form method="POST" action="{{ route('leads.destroy', $lead) }}" onsubmit="return confirm(@js('Delete '.$lead->email.' and its emails? This cannot be undone.'))">
                            @csrf
                            @method('DELETE')
                            <button class="rounded border border-red-200 px-2 py-0.5 text-xs text-red-700 hover:bg-red-50">Delete</button>
                        </form>
                    @endif
                    @if ($lead->status->value === 'active')
                        <form method="POST" action="{{ route('leads.stop', $lead) }}" onsubmit="return confirm(@js('Stop all further emails to '.$lead->email.'?'))">
                            @csrf
                            <button class="rounded border border-slate-300 px-2 py-0.5 text-xs hover:bg-slate-100">Stop</button>
                        </form>
                    @endif
                </td>
            </tr>
        @empty
            <tr><td colspan="10" class="px-3 py-6 text-center text-slate-500">No leads here.</td></tr>
        @endforelse
        </tbody>
    </table>
</div>
<div class="mt-4">{{ $leads->links() }}</div>
<script>
    // "Export selected" is usable only with ticked leads; the header box ticks the whole page.
    (() => {
        const boxes = [...document.querySelectorAll('input[name="ids[]"]')], all = document.getElementById('export_all');
        const button = document.getElementById('export_selected'), note = document.getElementById('export_count');
        const update = () => {
            const n = boxes.filter(b => b.checked).length;
            button.disabled = n === 0;
            note.textContent = n === 0 ? 'Tick leads below to export them.' : `${n} ${n === 1 ? 'lead' : 'leads'} ticked.`;
            if (all) { all.checked = n > 0 && n === boxes.length; all.indeterminate = n > 0 && n < boxes.length; }
        };
        boxes.forEach(b => b.addEventListener('change', update));
        all?.addEventListener('change', () => { boxes.forEach(b => b.checked = all.checked); update(); });
        update();
    })();
</script>
@endsection
