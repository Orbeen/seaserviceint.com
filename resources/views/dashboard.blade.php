@extends('layouts.app')

@section('title', 'Dashboard')

@section('content')
<h1 class="mb-4 text-xl font-semibold">Dashboard</h1>

@if ($warnings)
    <ul class="mb-4 space-y-1 rounded border border-amber-200 bg-amber-50 px-3 py-2 text-sm text-amber-900" role="alert">
        @foreach ($warnings as $warning) <li>{{ $warning }}</li> @endforeach
    </ul>
@endif

<div class="mb-6 grid grid-cols-2 gap-3 lg:grid-cols-4">
    @foreach ([
        ['Active leads', $counts['active'], route('leads.index', ['status' => 'active'])],
        ['Sent today', $counts['sentToday'], null],
        ['Replies waiting', $counts['waitingReplies'], route('replies.index')],
        ['Problems', $counts['problems'], null],
    ] as [$label, $value, $link])
        <div class="rounded-lg border border-slate-200 bg-white p-4">
            <p class="text-sm text-slate-500">{{ $label }}</p>
            <p @class(['text-2xl font-semibold', 'text-red-700' => $label === 'Problems' && $value > 0])>
                @if ($link) <a href="{{ $link }}" class="hover:underline">{{ $value }}</a> @else {{ $value }} @endif
            </p>
        </div>
    @endforeach
</div>

<section class="rounded-lg border border-slate-200 bg-white">
    <h2 class="border-b border-slate-200 px-4 py-3 font-medium">Emails that need you</h2>
    <ul class="divide-y divide-slate-100 text-sm">
    @forelse ($problems as $m)
        <li class="flex flex-col gap-1 px-4 py-3 sm:flex-row sm:items-center sm:gap-4">
            <span class="w-56 shrink-0">{{ $m->lead->email }} · Email {{ $m->step }}</span>
            <span class="flex-1 text-slate-600">
                <span class="font-medium {{ $m->status->value === 'unknown' ? 'text-amber-700' : 'text-red-700' }}">{{ $m->status->value === 'unknown' ? 'May have been sent' : 'Not sent' }}:</span>
                {{ $m->error }}
            </span>
            @include('partials.problem-actions', ['m' => $m])
        </li>
    @empty
        <li class="px-4 py-6 text-center text-slate-500">Nothing needs you right now.</li>
    @endforelse
    </ul>
</section>
@endsection
