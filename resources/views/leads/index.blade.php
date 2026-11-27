@extends('layouts.app')

@section('title', 'Leads')

@section('content')
<h1 class="mb-4 text-xl font-semibold">Leads</h1>

<section class="mb-6 rounded-lg border border-slate-200 bg-white p-4">
    <h2 class="mb-3 font-medium">Add a lead</h2>
    <form method="POST" action="{{ route('leads.store') }}" class="grid gap-3 sm:grid-cols-2 lg:grid-cols-5 lg:items-end">
        @csrf
        <div class="lg:col-span-2">
            <label for="email" class="mb-1 block text-sm font-medium">Email</label>
            <input id="email" name="email" type="email" value="{{ old('email') }}" required maxlength="255"
                   class="w-full rounded border border-slate-300 px-3 py-2">
        </div>
        <div>
            <label for="name" class="mb-1 block text-sm font-medium">Name</label>
            <input id="name" name="name" value="{{ old('name') }}" maxlength="100" class="w-full rounded border border-slate-300 px-3 py-2">
        </div>
        <div>
            <label for="company" class="mb-1 block text-sm font-medium">Company</label>
            <input id="company" name="company" value="{{ old('company') }}" maxlength="150" class="w-full rounded border border-slate-300 px-3 py-2">
        </div>
        <div>
            <label for="send_choice" class="mb-1 block text-sm font-medium">Send from</label>
            <select id="send_choice" name="send_choice" class="w-full rounded border border-slate-300 px-3 py-2">
                @foreach (['both' => 'All (split)', 'gmail' => 'Gmail', 'office' => 'Office', 'agency' => 'Agency'] as $value => $label)
                    <option value="{{ $value }}" @selected(old('send_choice', 'both') === $value)>{{ $label }}</option>
                @endforeach
            </select>
        </div>
        <div class="sm:col-span-2 lg:col-span-5">
            @if ($errors->any())
                <ul class="mb-2 text-sm text-red-600" role="alert">
                    @foreach ($errors->all() as $error) <li>{{ $error }}</li> @endforeach
                </ul>
            @endif
            <button class="rounded bg-sky-700 px-4 py-2 font-medium text-white hover:bg-sky-800">Add lead and start emails</button>
            <span class="mt-2 block text-sm text-slate-500 sm:mt-0 sm:ml-3 sm:inline">
                @foreach ($mailboxes as $mb)
                    {{ $mb->label() }}: {{ $mb->isConnected() ? 'connected' : 'not connected' }}@if (! $loop->last) · @endif
                @endforeach
            </span>
        </div>
    </form>
</section>

<nav class="mb-3 flex flex-wrap gap-2 text-sm" aria-label="Filter by status">
    <a href="{{ route('leads.index') }}" @class(['rounded-full px-3 py-1', 'bg-sky-700 text-white' => ! $status, 'bg-white border border-slate-200' => $status])>All</a>
    @foreach (\App\Enums\LeadStatus::cases() as $case)
        <a href="{{ route('leads.index', ['status' => $case->value]) }}" @class(['rounded-full px-3 py-1', 'bg-sky-700 text-white' => $status === $case, 'bg-white border border-slate-200' => $status !== $case])>{{ $case->label() }}</a>
    @endforeach
</nav>

<div class="overflow-x-auto rounded-lg border border-slate-200 bg-white">
    <table class="w-full text-left text-sm">
        <thead class="border-b border-slate-200 bg-slate-50 text-slate-600">
            <tr><th class="px-3 py-2">Email</th><th class="px-3 py-2">Name</th><th class="px-3 py-2">Company</th><th class="px-3 py-2">From</th><th class="px-3 py-2">Status</th><th class="px-3 py-2">Emails</th><th class="px-3 py-2">Added</th><th class="px-3 py-2"><span class="sr-only">Actions</span></th></tr>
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
                <td class="px-3 py-2">{{ $lead->mailbox->label() }}</td>
                <td class="px-3 py-2">{{ $lead->status->label() }}</td>
                <td class="px-3 py-2">
                    {{ $lead->messages->where('status.value', 'sent')->count() }} of 3 sent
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
            <tr><td colspan="8" class="px-3 py-6 text-center text-slate-500">No leads here.</td></tr>
        @endforelse
        </tbody>
    </table>
</div>
<div class="mt-4">{{ $leads->links() }}</div>
@endsection
