@extends('layouts.app')

@section('title', 'Settings · '.$setName)

@section('content')
@include('settings._tabs', ['current' => $phase === 2 ? 'phase2' : ($set?->id ?? 'general')])

<form method="POST" action="{{ $phase === 2 ? route('settings.phase2.update') : ($set ? route('settings.sequence.update', $set) : route('settings.update')) }}" class="space-y-6">
    @csrf
    @method('PUT')

    <section class="rounded-lg border border-slate-200 bg-white p-4">
        <h2 class="mb-1 font-medium">Emails for {{ $setName }}</h2>
        @if ($phase === 2)
            <p class="mb-2 text-sm text-slate-500">Phase 2 leads get these: companies abroad found with Keywords, Analyzer or the Email finder, asked to send a quote or list us as their Bangladesh agent. Their department does not change the emails.</p>
        @elseif ($set)
            <p class="mb-2 text-sm {{ $setReady ? 'text-emerald-700' : 'text-amber-700' }}">
                {{ $setReady ? "New {$set->name} leads get these emails." : "Not complete: new {$set->name} leads get the General emails until the subject and all three texts are written." }}
                @if ($setInUse) Leads already use these emails, so every field is required. @endif
            </p>
        @else
            <p class="mb-2 text-sm text-slate-500">Phase 1 (vessel) leads with no department, or whose department has no emails of its own, get these.</p>
        @endif
        <p class="mb-4 text-sm text-slate-500">You can use <code>@{{recipient}}</code> (the contact person, or "Ocean Line Operations team"), <code>@{{name}}</code>, <code>@{{company}}</code>, <code>@{{department}}</code>, <code>@{{vessel}}</code> and <code>@{{eta}}</code> (the arrival day, like 7 Dec 2026).
            Put a part in double square brackets to leave it out when its value is missing: <code>[[@{{vessel}}, ]]</code>. "Dear <code>@{{company}} @{{department}}</code> team," becomes "Dear Ocean Line Operations team,", or "Dear Ocean Line team," when the lead has no department. Emails 2 and 3 are sent as replies in the thread of email 1, with its subject. An unsubscribe line is added at the end.</p>
        @if ($phase === 1)
            <p class="mb-4 text-sm text-slate-500">Vessel leads (with an ETA) get an email every 2 days through the ETA day, however many that is: after email 3, emails 2 and 3 take turns. The day gaps below are for leads without a vessel.</p>
        @endif

        @foreach ([1, 2, 3] as $n)
            <fieldset class="mb-5">
                <legend class="mb-2 text-sm font-semibold">Email {{ $n }}
                    @if ($n === 1) (sent right away) @endif
                </legend>
                @if ($n === 1)
                    <label for="subject_1" class="mb-1 block text-sm">Subject</label>
                    <input id="subject_1" name="subject_1" value="{{ old('subject_1', $steps[1]->subject) }}" maxlength="200" required
                           class="mb-2 w-full rounded border border-slate-300 px-3 py-2">
                @else
                    <label for="day_{{ $n }}" class="mb-1 block text-sm">Days after email 1</label>
                    <input id="day_{{ $n }}" name="day_{{ $n }}" type="number" min="1" max="60" required
                           value="{{ old('day_'.$n, $steps[$n]->day_offset) }}" class="mb-2 w-24 rounded border border-slate-300 px-3 py-2">
                @endif
                <label for="body_{{ $n }}" class="mb-1 block text-sm">Text</label>
                <textarea id="body_{{ $n }}" name="body_{{ $n }}" rows="7" required maxlength="20000"
                          class="w-full rounded border border-slate-300 px-3 py-2 font-mono text-sm">{{ old('body_'.$n, $steps[$n]->body) }}</textarea>
            </fieldset>
        @endforeach
    </section>

    <button class="rounded bg-sky-700 px-4 py-2 font-medium text-white hover:bg-sky-800">Save {{ $setName }} emails</button>
</form>
@endsection
