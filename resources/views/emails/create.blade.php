@extends('layouts.app')

@section('title', 'New email')

@section('content')
<h1 class="mb-1 text-xl font-semibold">New email</h1>
<p class="mb-4 text-sm text-slate-500">One email, sent right away, with no follow-ups. An unsubscribe line is added at the end.
    Replies show on Replies. If the address is already a lead, its sequence carries on as before.</p>

@if ($mailboxes->isEmpty())
    <p class="rounded border border-amber-200 bg-amber-50 px-3 py-2 text-sm text-amber-800">No mailbox is connected. Connect one in Settings first.</p>
@else
<form method="POST" action="{{ route('emails.store') }}" class="space-y-4 rounded-lg border border-slate-200 bg-white p-4">
    @csrf
    @if ($errors->any())
        <ul class="rounded border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-700" role="alert">
            @foreach ($errors->all() as $error) <li>{{ $error }}</li> @endforeach
        </ul>
    @endif
    <div class="grid gap-3 sm:grid-cols-2">
        <div>
            <label for="mailbox" class="mb-1 block text-sm font-medium">Send from</label>
            <select id="mailbox" name="mailbox" required class="w-full rounded border border-slate-300 px-3 py-2">
                @foreach ($mailboxes as $mb)
                    <option value="{{ $mb->key }}" @selected(old('mailbox') === $mb->key)>{{ $mb->label() }} ({{ $mb->address }})</option>
                @endforeach
            </select>
        </div>
        <div>
            <label for="to" class="mb-1 block text-sm font-medium">To</label>
            <input id="to" name="to" type="email" value="{{ old('to') }}" required maxlength="255" class="w-full rounded border border-slate-300 px-3 py-2">
        </div>
        <div>
            <label for="company" class="mb-1 block text-sm font-medium">Company <span class="font-normal text-slate-500">(optional)</span></label>
            <input id="company" name="company" value="{{ old('company') }}" maxlength="150" class="w-full rounded border border-slate-300 px-3 py-2">
        </div>
        <div>
            <label for="department_id" class="mb-1 block text-sm font-medium">Department <span class="font-normal text-slate-500">(optional)</span></label>
            <select id="department_id" name="department_id" class="w-full rounded border border-slate-300 px-3 py-2">
                <option value="">None</option>
                @foreach ($departments as $dept)
                    <option value="{{ $dept->id }}" @selected(old('department_id') === (string) $dept->id)>{{ $dept->name }}</option>
                @endforeach
            </select>
        </div>
    </div>
    <div>
        <label for="subject" class="mb-1 block text-sm font-medium">Subject</label>
        <input id="subject" name="subject" value="{{ old('subject') }}" required maxlength="200" class="w-full rounded border border-slate-300 px-3 py-2">
    </div>
    <div>
        <label for="body" class="mb-1 block text-sm font-medium">Text</label>
        <textarea id="body" name="body" rows="10" required maxlength="20000" class="w-full rounded border border-slate-300 px-3 py-2 font-mono text-sm">{{ old('body') }}</textarea>
    </div>
    <button class="rounded bg-sky-700 px-4 py-2 font-medium text-white hover:bg-sky-800">Send now</button>
</form>
@endif
@endsection
