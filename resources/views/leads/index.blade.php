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
                @foreach (['both' => 'Both (split)', 'gmail' => 'Gmail', 'office' => 'Office'] as $value => $label)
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
            <span class="ml-3 text-sm text-slate-500">
                @foreach ($mailboxes as $mb)
                    {{ $mb->label() }}: {{ $mb->isConnected() ? 'connected' : 'not connected' }}@if (! $loop->last) · @endif
                @endforeach
            </span>
        </div>
    </form>
</section>

<div class="overflow-x-auto rounded-lg border border-slate-200 bg-white">
    <table class="w-full text-left text-sm">
        <thead class="border-b border-slate-200 bg-slate-50 text-slate-600">
            <tr><th class="px-3 py-2">Email</th><th class="px-3 py-2">Name</th><th class="px-3 py-2">Company</th><th class="px-3 py-2">From</th><th class="px-3 py-2">Status</th><th class="px-3 py-2">Added</th></tr>
        </thead>
        <tbody>
        @forelse ($leads as $lead)
            <tr class="border-b border-slate-100">
                <td class="px-3 py-2">{{ $lead->email }}</td>
                <td class="px-3 py-2">{{ $lead->name }}</td>
                <td class="px-3 py-2">{{ $lead->company }}</td>
                <td class="px-3 py-2">{{ $lead->mailbox->label() }}</td>
                <td class="px-3 py-2">{{ $lead->status->label() }}</td>
                <td class="px-3 py-2 whitespace-nowrap">{{ $lead->created_at->format('j M Y, H:i') }}</td>
            </tr>
        @empty
            <tr><td colspan="6" class="px-3 py-6 text-center text-slate-500">No leads yet.</td></tr>
        @endforelse
        </tbody>
    </table>
</div>
<div class="mt-4">{{ $leads->links() }}</div>
@endsection
