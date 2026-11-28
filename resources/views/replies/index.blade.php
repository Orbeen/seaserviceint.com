@extends('layouts.app')

@section('title', 'Replies')

@section('content')
<h1 class="mb-4 text-xl font-semibold">Replies</h1>

@include('partials.department-filter')

<div class="overflow-hidden rounded-lg border border-slate-200 bg-white">
    <ul class="divide-y divide-slate-100">
    @forelse ($leads as $lead)
        @php($last = $latest[$lead->id] ?? null)
        <li>
            <a href="{{ route('replies.show', $lead) }}" class="flex flex-col gap-1 px-4 py-3 hover:bg-slate-50 sm:flex-row sm:items-center sm:gap-4">
                <span class="w-64 shrink-0">
                    <span @class(['block', 'font-semibold text-slate-900' => $lead->unread_count > 0])>{{ $lead->name ?: ($lead->company ?: $lead->email) }}</span>
                    <span class="block text-xs text-slate-500">{{ $lead->email }}@if ($lead->department) · {{ $lead->department->name }}@endif · {{ $lead->mailbox->label() }}</span>
                </span>
                <span class="min-w-0 flex-1 truncate text-sm text-slate-600">{{ \Illuminate\Support\Str::limit(preg_replace('/\s+/', ' ', (string) $last?->body), 140) }}</span>
                <span class="flex shrink-0 items-center gap-2 text-xs text-slate-500">
                    @if ($lead->unread_count > 0)
                        <span class="rounded-full bg-sky-700 px-2 py-0.5 font-medium text-white">{{ $lead->unread_count }} new</span>
                    @endif
                    {{ $last?->received_at?->format('j M, H:i') }}
                </span>
            </a>
        </li>
    @empty
        <li class="px-4 py-6 text-center text-slate-500">No replies yet.</li>
    @endforelse
    </ul>
</div>
<div class="mt-4">{{ $leads->links() }}</div>
@endsection
