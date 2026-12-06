@extends('layouts.app')

@section('title', 'Inbox · '.$mailbox->label())

@section('content')
<h1 class="mb-1 text-xl font-semibold">Inbox</h1>
<p class="mb-4 text-sm text-slate-500">Unread replies to our emails are on top in green. Below is every email in the mailbox, newest first, read live; opening one of those leaves it unread in the mailbox.</p>

<nav class="mb-4 flex flex-wrap gap-2 text-sm" aria-label="Mailbox">
    @foreach ($mailboxes as $mb)
        <a href="{{ route('inbox.index', $mb->key) }}" @class(['rounded-full px-3 py-1', 'bg-sky-700 text-white' => $mb->is($mailbox), 'border border-slate-200 bg-white' => ! $mb->is($mailbox)])
           @if ($mb->is($mailbox)) aria-current="page" @endif>{{ $mb->label() }} <span class="opacity-75">{{ $mb->address }}</span></a>
    @endforeach
</nav>

@if ($unread->isNotEmpty())
    <section class="mb-6 overflow-hidden rounded-lg border border-emerald-300 bg-emerald-50" aria-labelledby="unread_replies">
        <h2 id="unread_replies" class="border-b border-emerald-200 px-4 py-2 text-sm font-semibold text-emerald-900">Unread replies ({{ $unread->count() }})</h2>
        <ul class="divide-y divide-emerald-100">
            @foreach ($unread as $m)
                <li>
                    <a href="{{ route('replies.show', $m->lead) }}" class="flex flex-col gap-1 border-l-4 border-emerald-500 px-4 py-3 hover:bg-emerald-100 sm:flex-row sm:items-center sm:gap-4">
                        <span class="w-72 shrink-0">
                            <span class="block truncate text-sm font-semibold text-slate-900">{{ $m->from_address }}</span>
                            <span class="block truncate text-xs text-emerald-900">{{ $m->lead->phase === 2 ? 'Phase 2 · '.($m->lead->company ?: 'agent list') : ($m->lead->vesselCall?->vessel ?? ($m->lead->vessel ?: 'No vessel')) }} · {{ $m->lead->department?->name ?? 'General' }}
                                @if ($m->lead->status === \App\Enums\LeadStatus::Unsubscribed) · <b class="text-red-700">Asked to stop</b>
                                @elseif (\App\Replies\ReplyProcessor::optOut((string) $m->body) === 'soft') · <b class="text-amber-800">Sounds like a no</b>@endif</span>
                        </span>
                        <span class="min-w-0 flex-1 truncate text-sm"><span class="font-medium">{{ $m->subject !== '' ? $m->subject : '(no subject)' }}</span> <span class="text-slate-600">{{ \Illuminate\Support\Str::limit(preg_replace('/\s+/', ' ', (string) $m->body), 100) }}</span></span>
                        <span class="shrink-0 text-xs text-slate-600">{{ $m->received_at?->format('j M, H:i') }}</span>
                    </a>
                </li>
            @endforeach
        </ul>
    </section>
@endif

@if (! $mailbox->isConnected())
    <p class="rounded border border-amber-200 bg-amber-50 px-3 py-2 text-sm text-amber-800">{{ $mailbox->label() }} is not connected.</p>
@elseif ($error)
    <p class="rounded border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-700" role="alert">{{ $error }}</p>
@else
    <div class="overflow-hidden rounded-lg border border-slate-200 bg-white">
        <ul class="divide-y divide-slate-100">
            @forelse ($result['mails'] as $mail)
                @php($reply = $threads[$mail['id']] ?? null)
                @continue($reply && ! $reply->read_at) {{-- already on top --}}
                <li>
                    <a href="{{ $reply ? route('replies.show', $reply->lead) : route('inbox.show', ['mailbox' => $mailbox->key, 'id' => $mail['id']]) }}" class="flex flex-col gap-1 px-4 py-3 hover:bg-slate-50 sm:flex-row sm:items-center sm:gap-4">
                        <span class="w-72 shrink-0 truncate text-sm">{{ $mail['from'] }}@if ($reply)<span class="block truncate text-xs text-slate-500">Reply · {{ $reply->lead->phase === 2 ? 'Phase 2 · '.($reply->lead->company ?: 'agent list') : ($reply->lead->vesselCall?->vessel ?? ($reply->lead->vessel ?: 'No vessel')) }} · {{ $reply->lead->department?->name ?? 'General' }}</span>@endif</span>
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
