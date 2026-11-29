@extends('layouts.app')

@section('title', $lead->email)

@section('content')
<p class="mb-2 text-sm"><a href="{{ route('leads.index') }}" class="text-sky-700 underline">&larr; Leads</a></p>
<h1 class="text-xl font-semibold">{{ $lead->email }}</h1>
<p class="mb-5 text-sm text-slate-600">
    {{ collect([$lead->name, $lead->company, $lead->department?->name, $lead->vessel])->filter()->implode(' · ') }}
    · {{ $lead->status->label() }}
    · Emails: {{ $lead->sequenceDepartment?->name ?? 'General' }}
</p>

@if ($errors->any())
    <ul class="mb-4 rounded border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-700" role="alert">
        @foreach ($errors->all() as $error) <li>{{ $error }}</li> @endforeach
    </ul>
@endif

@php($nextId = $emails->first(fn ($e) => $e['message']->status->value === 'scheduled')['message']->id ?? null)
@forelse ($emails as ['message' => $m, 'preview' => $p])
    @php($editable = $m->status->value === 'scheduled')
    @php($edited = filled($m->override_body))
    @php($footer = \App\Sequence\Renderer::FOOTER)
    <section class="mb-5 rounded-lg border border-slate-200 bg-white">
        <header class="flex flex-wrap items-center gap-x-4 gap-y-1 border-b border-slate-100 px-4 py-2 text-sm">
            <h2 class="font-semibold">Email {{ $m->step }}</h2>
            <span @class(['rounded-full px-2 py-0.5 text-xs',
                'bg-emerald-50 text-emerald-800' => $m->status->value === 'sent',
                'bg-sky-50 text-sky-800' => $editable,
                'bg-slate-100 text-slate-600' => ! $editable && $m->status->value !== 'sent'])>
                {{ ucfirst($m->status->value) }}{{ $m->sent_at ? ' '.$m->sent_at->format('j M, H:i') : ($editable && $m->due_at ? ' · due '.$m->due_at->format('j M, H:i') : '') }}
            </span>
            @if ($edited) <span class="rounded-full bg-amber-50 px-2 py-0.5 text-xs text-amber-800">Edited for this lead</span> @endif
        </header>
        <dl class="grid grid-cols-[5rem_1fr] gap-x-3 gap-y-1 px-4 pt-3 text-sm">
            <dt class="text-slate-500">From</dt><dd>{{ $p['from'] }}</dd>
            <dt class="text-slate-500">To</dt><dd>{{ $p['to'] }}</dd>
            <dt class="text-slate-500">Subject</dt><dd class="font-medium">{{ $p['subject'] }}</dd>
        </dl>

        @if ($editable)
            <details class="px-4 pb-4" @if (($errors->any() && old('message_id') == $m->id) || (! $errors->any() && $m->id === $nextId)) open @endif>
                <summary class="cursor-pointer py-2 text-sm text-sky-700 underline">Show / edit the text</summary>
                <form method="POST" action="{{ route('messages.text', $m) }}" class="space-y-2">
                    @csrf
                    @method('PUT')
                    <input type="hidden" name="message_id" value="{{ $m->id }}">
                    @if ($m->step === 1)
                        <label for="subject_{{ $m->id }}" class="block text-sm font-medium">Subject</label>
                        <input id="subject_{{ $m->id }}" name="subject" maxlength="200" value="{{ old('message_id') == $m->id ? old('subject') : $p['subject'] }}"
                               class="w-full rounded border border-slate-300 px-3 py-2 text-sm">
                    @endif
                    <label for="body_{{ $m->id }}" class="block text-sm font-medium">Text</label>
                    <textarea id="body_{{ $m->id }}" name="body" rows="14" maxlength="20000"
                              class="w-full rounded border border-slate-300 px-3 py-2 font-mono text-sm">{{ old('message_id') == $m->id ? old('body') : (str_ends_with($p['body'], $footer) ? substr($p['body'], 0, -strlen($footer)) : $p['body']) }}</textarea>
                    <p class="text-xs text-slate-500">Changes apply to this lead only. The "reply STOP" line is added at the end when it is sent.</p>
                    <div class="flex flex-wrap gap-2">
                        <button class="rounded bg-sky-700 px-3 py-1.5 text-sm font-medium text-white hover:bg-sky-800">Save for this lead</button>
                    </div>
                </form>
                @if ($edited)
                    <form method="POST" action="{{ route('messages.text', $m) }}" class="mt-2">
                        @csrf
                        @method('DELETE')
                        <button class="rounded border border-slate-300 px-3 py-1.5 text-sm hover:bg-slate-100">Use the department's text again</button>
                    </form>
                @endif
            </details>
        @else
            <pre class="mx-4 mb-4 mt-2 max-h-96 overflow-auto whitespace-pre-wrap rounded bg-slate-50 p-3 font-sans text-sm">{{ $p['body'] }}</pre>
        @endif
    </section>
@empty
    <p class="text-sm text-slate-500">This lead has no sequence emails (it was written to from New email).</p>
@endforelse
@endsection
