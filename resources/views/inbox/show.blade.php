@extends('layouts.app')

@section('title', $mail['subject'] ?? 'Inbox')

@section('content')
<p class="mb-3 text-sm"><a href="{{ url()->previous() !== url()->current() ? url()->previous() : route('inbox.index', $mailbox->key) }}" class="text-sky-700 underline">&larr; {{ $mailbox->label() }} inbox</a></p>

@if ($error)
    <p class="rounded border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-700" role="alert">{{ $error }}</p>
@else
    <article class="rounded-lg border border-slate-200 bg-white">
        <header class="border-b border-slate-100 px-4 py-3">
            <h1 class="mb-2 text-lg font-semibold">{{ $mail['subject'] !== '' ? $mail['subject'] : '(no subject)' }}</h1>
            <dl class="grid grid-cols-[4rem_1fr] gap-x-3 gap-y-1 text-sm">
                <dt class="text-slate-500">From</dt><dd>{{ $mail['from'] }}</dd>
                <dt class="text-slate-500">To</dt><dd>{{ $mail['to'] }}</dd>
                <dt class="text-slate-500">Date</dt><dd>{{ $mail['date']?->format('j M Y, H:i') }}</dd>
            </dl>
        </header>
        {{-- Shown as text only: no HTML, images or links from the sender run here. --}}
        <pre class="whitespace-pre-wrap break-words px-4 py-4 font-sans text-sm">{{ $mail['body'] }}</pre>
    </article>
@endif
@endsection
