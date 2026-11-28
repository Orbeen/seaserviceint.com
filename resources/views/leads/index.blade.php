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

    <form method="POST" action="{{ route('leads.store') }}">
        @csrf
        <p class="mb-2 text-sm text-slate-600">Copy these four columns from Excel or Google Sheets and paste them below, one lead per line.</p>

        {{-- The columns, laid out like the spreadsheet they come from. --}}
        <div class="mb-2 grid grid-cols-2 gap-px overflow-hidden rounded border border-slate-200 bg-slate-200 text-xs sm:grid-cols-4">
            <div class="bg-slate-50 px-3 py-2"><p class="font-semibold text-slate-800">1. Email</p><p class="text-slate-500">Required</p></div>
            <div class="bg-slate-50 px-3 py-2"><p class="font-semibold text-slate-800">2. Company</p><p class="text-slate-500">Required, used in "Dear … team"</p></div>
            <div class="bg-slate-50 px-3 py-2">
                <p class="font-semibold text-slate-800">3. Department</p>
                <p class="text-slate-500">
                    Optional:
                    @forelse ($departments as $dept)
                        {{ $dept->name }}@if (! $loop->last), @endif
                    @empty
                        <a href="{{ route('settings.edit') }}" class="text-sky-700 underline">add departments in Settings</a>
                    @endforelse
                </p>
            </div>
            <div class="bg-slate-50 px-3 py-2"><p class="font-semibold text-slate-800">4. Mailbox</p><p class="text-slate-500">Optional: <strong>auto</strong> (takes turns), gmail, office, agency</p></div>
        </div>

        <label for="leads" class="sr-only">Leads, one per line</label>
        <textarea id="leads" name="leads" rows="8" required spellcheck="false" aria-describedby="leads_count"
                  placeholder="ops@oceanline.com&#9;Ocean Line&#9;Operations&#9;auto&#10;purchase@bluefleet.com&#9;Blue Fleet&#9;Purchasing&#9;office"
                  @class(['w-full rounded border px-3 py-2 font-mono text-sm', 'border-red-300' => $errors->has('leads'), 'border-slate-300' => ! $errors->has('leads')])>{{ old('leads') }}</textarea>
        <p id="leads_count" class="mb-3 text-xs text-slate-500" aria-live="polite">
            Up to {{ \App\Leads\ImportLeads::MAX_LINES }} at a time. A header row (email, company, …) is skipped.
        </p>

        @if ($errors->any())
            <div class="mb-3 rounded border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-700" role="alert">
                <p class="font-medium">Nothing was added. Fix these lines and press the button again:</p>
                <ul class="mt-1 list-disc pl-5">
                    @foreach ($errors->all() as $error) <li>{{ $error }}</li> @endforeach
                </ul>
            </div>
        @endif

        <div class="flex flex-wrap items-center gap-3">
            <button class="rounded bg-sky-700 px-4 py-2 font-medium text-white hover:bg-sky-800">Add leads and start emails</button>
            <span class="text-xs text-slate-500">All lines are checked first; if one has a problem, none are added.</span>
        </div>
    </form>
</section>
<script>
    // Live line count, so a paste that lost or doubled rows is noticed before sending.
    (() => {
        const box = document.getElementById('leads'), out = document.getElementById('leads_count'), max = {{ \App\Leads\ImportLeads::MAX_LINES }};
        const hint = out.textContent;
        const update = () => {
            const lines = box.value.split(/\r\n|\r|\n/).filter(l => l.trim() !== '');
            if (lines.length && /^\s*"?email"?\s*[\t,]/i.test(lines[0])) lines.shift();
            const n = lines.length;
            out.textContent = n === 0 ? hint : `${n} ${n === 1 ? 'lead' : 'leads'} ready` + (n > max ? ` — too many, at most ${max} at a time.` : '.');
            out.className = 'mb-3 text-xs ' + (n > max ? 'text-red-700' : n ? 'text-slate-700' : 'text-slate-500');
        };
        box.addEventListener('input', update);
        update();
    })();
</script>

@include('partials.department-filter')

<nav class="mb-3 flex flex-wrap gap-2 text-sm" aria-label="Filter by status">
    <a href="{{ route('leads.index', array_filter(['department' => request('department')])) }}" @class(['rounded-full px-3 py-1', 'bg-sky-700 text-white' => ! $status, 'bg-white border border-slate-200' => $status])>All</a>
    @foreach (\App\Enums\LeadStatus::cases() as $case)
        <a href="{{ route('leads.index', array_filter(['status' => $case->value, 'department' => request('department')])) }}" @class(['rounded-full px-3 py-1', 'bg-sky-700 text-white' => $status === $case, 'bg-white border border-slate-200' => $status !== $case])>{{ $case->label() }}</a>
    @endforeach
</nav>

<div class="overflow-x-auto rounded-lg border border-slate-200 bg-white">
    <table class="w-full text-left text-sm">
        <thead class="border-b border-slate-200 bg-slate-50 text-slate-600">
            <tr><th class="px-3 py-2">Email</th><th class="px-3 py-2">Name</th><th class="px-3 py-2">Company</th><th class="px-3 py-2">Department</th><th class="px-3 py-2">From</th><th class="px-3 py-2">Status</th><th class="px-3 py-2">Emails</th><th class="px-3 py-2">Added</th><th class="px-3 py-2"><span class="sr-only">Actions</span></th></tr>
        </thead>
        <tbody>
        @forelse ($leads as $lead)
            {{-- The next email only waits on time once the one before it was sent. --}}
            @php($next = $lead->messages->first(fn ($m) => $m->status->value === 'scheduled'
                && ($m->step === 1 || $lead->messages->firstWhere('step', $m->step - 1)?->status->value === 'sent')))
            @php($problems = $lead->messages->filter(fn ($m) => in_array($m->status->value, ['failed', 'unknown'], true)))
            <tr class="border-b border-slate-100 align-top">
                <td class="px-3 py-2">{{ $lead->email }}</td>
                <td class="px-3 py-2">{{ $lead->name }}</td>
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
                    @if ($lead->status->value === 'active')
                        <form method="POST" action="{{ route('leads.stop', $lead) }}" onsubmit="return confirm(@js('Stop all further emails to '.$lead->email.'?'))">
                            @csrf
                            <button class="rounded border border-slate-300 px-2 py-0.5 text-xs hover:bg-slate-100">Stop</button>
                        </form>
                    @endif
                </td>
            </tr>
        @empty
            <tr><td colspan="9" class="px-3 py-6 text-center text-slate-500">No leads here.</td></tr>
        @endforelse
        </tbody>
    </table>
</div>
<div class="mt-4">{{ $leads->links() }}</div>
@endsection
