@extends('layouts.app')

@section('title', 'Inbox · '.$lead->email)

@section('content')
<p class="mb-2 text-sm"><a href="{{ route('inbox') }}" class="text-sky-700 hover:underline">← Inbox</a></p>
<h1 class="text-xl font-semibold">{{ $lead->name ?: $lead->email }}</h1>
<p class="mb-4 text-sm text-slate-500">{{ $lead->email }}@if ($lead->vesselCall?->vessel ?? $lead->vessel) · {{ $lead->vesselCall?->vessel ?? $lead->vessel }}@endif · {{ $lead->department?->name ?? 'General' }}@if ($lead->company) · {{ $lead->company }}@endif · {{ $lead->status->label() }} · {{ $lead->mailbox->label() }}</p>

@if ($lead->status !== \App\Enums\LeadStatus::Unsubscribed)
    @php($soundsNo = $messages->contains(fn ($m) => $m->direction === 'in' && ! $m->is_auto && \App\Replies\ReplyProcessor::optOut((string) $m->body) === 'soft'))
    <form method="POST" action="{{ route('replies.unsubscribe', $lead) }}" @class(['mb-4 flex flex-wrap items-center gap-3 text-sm', 'rounded-lg border border-amber-300 bg-amber-50 p-3' => $soundsNo])
          onsubmit="return confirm(@js('Never email '.$lead->email.' again, for any vessel?'))">
        @csrf
        @if ($soundsNo)<span class="font-medium text-amber-900">This reply sounds like a no (for example "not interested").</span>@endif
        <button @class(['rounded px-3 py-1.5', 'bg-amber-700 font-medium text-white hover:bg-amber-800' => $soundsNo, 'border border-slate-300 bg-white text-slate-700 hover:bg-slate-50' => ! $soundsNo])>Stop for good</button>
        <span class="text-xs text-slate-500">This address is never emailed again, for any vessel.</span>
    </form>
@endif

<ol class="mb-6 space-y-3">
@foreach ($messages as $m)
    @php($in = $m->direction === 'in')
    <li @class([
        'rounded-lg border p-4',
        'border-sky-200 bg-white' => $in && ! $m->is_auto,
        'border-slate-200 bg-slate-50' => ! $in,
        'border-amber-200 bg-amber-50' => $in && $m->is_auto,
        'sm:ml-12' => ! $in,
        'sm:mr-12' => $in,
    ])>
        <p class="mb-1 flex flex-wrap gap-x-3 text-xs text-slate-500">
            <span class="font-medium text-slate-700">{{ $in ? $m->from_address : 'You ('.$m->from_address.')' }}</span>
            <span>{{ ($m->sent_at ?? $m->received_at ?? $m->created_at)?->format('j M Y, H:i') }}</span>
            @if ($m->step) <span>Email {{ $m->step }}</span> @endif
            @if ($m->is_auto) <span class="text-amber-700">Automatic message</span> @endif
            @if (in_array($m->status->value, ['unknown', 'sending'], true)) <span class="text-red-700">May not have been sent</span> @endif
        </p>
        <p class="mb-2 text-sm font-medium">{{ $m->subject }}</p>
        <div class="whitespace-pre-wrap break-words text-sm">{{ $m->body }}</div>
    </li>
@endforeach
</ol>

<form method="POST" action="{{ route('replies.store', $lead) }}" class="rounded-lg border border-slate-200 bg-white p-4">
    @csrf
    <label for="body" class="mb-1 block text-sm font-medium">Your answer</label>
    <textarea id="body" name="body" rows="8" required maxlength="20000" class="w-full rounded border border-slate-300 px-3 py-2 text-sm">{{ old('body') }}</textarea>
    @error('body') <p class="mt-1 text-sm text-red-600" role="alert">{{ $message }}</p> @enderror
    <button class="mt-3 rounded bg-sky-700 px-4 py-2 font-medium text-white hover:bg-sky-800">Send answer</button>
</form>
@endsection
