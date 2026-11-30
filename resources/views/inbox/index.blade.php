@extends('layouts.app')

@section('title', 'Inbox · '.$mailbox->label())

@section('content')
<h1 class="mb-1 text-xl font-semibold">Inbox</h1>
<p class="mb-4 text-sm text-slate-500">Every email in the mailbox's inbox, newest first, read live. Opening one here leaves it unread in the mailbox. Replies to our emails also appear on Replies.</p>

<nav class="mb-4 flex flex-wrap gap-2 text-sm" aria-label="Mailbox">
    @foreach ($mailboxes as $mb)
        <a href="{{ route('inbox.index', $mb->key) }}" @class(['rounded-full px-3 py-1', 'bg-sky-700 text-white' => $mb->is($mailbox), 'border border-slate-200 bg-white' => ! $mb->is($mailbox)])
           @if ($mb->is($mailbox)) aria-current="page" @endif>{{ $mb->label() }} <span class="opacity-75">{{ $mb->address }}</span></a>
    @endforeach
</nav>

@if (! $mailbox->isConnected())
    <p class="rounded border border-amber-200 bg-amber-50 px-3 py-2 text-sm text-amber-800">{{ $mailbox->label() }} is not connected.</p>
@elseif ($error)
    <p class="rounded border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-700" role="alert">{{ $error }}</p>
@else
    <div class="overflow-hidden rounded-lg border border-slate-200 bg-white">
        <ul class="divide-y divide-slate-100">
            @forelse ($result['mails'] as $mail)
                <li>
                    <a href="{{ route('inbox.show', ['mailbox' => $mailbox->key, 'id' => $mail['id']]) }}" class="flex flex-col gap-1 px-4 py-3 hover:bg-slate-50 sm:flex-row sm:items-center sm:gap-4">
                        <span class="w-72 shrink-0 truncate text-sm">{{ $mail['from'] }}</span>
                        <span class="min-w-0 flex-1 truncate text-sm font-medium">{{ $mail['subject'] !== '' ? $mail['subject'] : '(no subject)' }}</span>
                        <span class="shrink-0 text-xs text-slate-500">{{ $mail['date']?->format('j M, H:i') }}</span>
                    </a>
                </li>
            @empty
                <li class="px-4 py-6 text-center text-sm text-slate-500">The inbox is empty.</li>
            @endforelse
        </ul>
    </div>
    <div class="mt-4 flex gap-2 text-sm">
        @if (request('page'))
            <a href="{{ route('inbox.index', $mailbox->key) }}" class="rounded border border-slate-300 bg-white px-3 py-1 hover:bg-slate-100">Newest</a>
        @endif
        @if ($result['next'])
            <a href="{{ route('inbox.index', ['mailbox' => $mailbox->key, 'page' => $result['next']]) }}" class="rounded border border-slate-300 bg-white px-3 py-1 hover:bg-slate-100">Older &rarr;</a>
        @endif
    </div>
@endif
@endsection
