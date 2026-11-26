@extends('layouts.app')

@section('title', 'Unsubscribe')

@section('content')
<div class="mx-auto mt-16 max-w-md rounded-lg border border-slate-200 bg-white p-6 text-center shadow-sm">
    <h1 class="mb-3 text-lg font-semibold">Unsubscribe</h1>
    @if ($justNow)
        <p>Done. You will get no more emails from us.</p>
    @elseif ($done)
        <p>You are already unsubscribed. You will get no more emails from us.</p>
    @else
        <p class="mb-4">Press the button and we will send you no more emails.</p>
        <form method="POST" action="{{ route('unsubscribe', $token) }}">
            <button class="rounded bg-sky-700 px-4 py-2 font-medium text-white hover:bg-sky-800">Unsubscribe</button>
        </form>
    @endif
</div>
@endsection
