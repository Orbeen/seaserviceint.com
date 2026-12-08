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
                {{ $setReady ? "New {$set->name} leads get these emails." : "Not complete: new {$set->name} leads get the General emails until the subject and every text are written." }}
                @if ($setInUse) Leads already use these emails, so every field is required. @endif
            </p>
        @else
            <p class="mb-2 text-sm text-slate-500">Phase 1 (vessel) leads with no department, or whose department has no emails of its own, get these.</p>
        @endif
        <p class="mb-4 text-sm text-slate-500">You can use <code>@{{recipient}}</code> (the contact person, or "Ocean Line Operations team"), <code>@{{name}}</code>, <code>@{{company}}</code>, <code>@{{department}}</code>, <code>@{{vessel}}</code> and <code>@{{eta}}</code> (the arrival day, like 7 Dec 2026).
            Put a part in double square brackets to leave it out when its value is missing: <code>[[@{{vessel}}, ]]</code>. "Dear <code>@{{company}} @{{department}}</code> team," becomes "Dear Ocean Line Operations team,", or "Dear Ocean Line team," when the lead has no department. Every email after the first is sent as a reply in the thread of email 1, with its subject. An unsubscribe line is added at the end.</p>
        @if ($phase === 1)
            <p class="mb-4 text-sm text-slate-500">Vessel leads (with an ETA) get an email every 2 days through the ETA day, however many that is: after the last email, emails 2 to the last take turns again. The day gaps below are for leads without a vessel.</p>
        @endif

        @foreach ($steps->keys() as $n)
            <fieldset class="mb-5">
                <legend class="mb-2 text-sm font-semibold">Email {{ $n }}
                    @if ($n === 1) (sent right away) @endif
                    @if ($n > 3 && $loop->last)
                        <button type="submit" name="remove" value="{{ $n }}" formnovalidate class="ml-2 rounded border border-slate-300 px-2 py-0.5 text-xs font-normal text-red-700 hover:bg-red-50">Remove email {{ $n }}</button>
                    @endif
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

        @php($new = $steps->keys()->last() + 1)
        <details class="rounded border border-dashed border-slate-300 p-3" @if (old('body_new') || $errors->has('body_new') || $errors->has('day_new')) open @endif>
            <summary class="cursor-pointer text-sm font-medium text-sky-700">+ Add template (email {{ $new }})</summary>
            <p class="mt-2 text-sm text-slate-500">Saved with the others when its text is written; left empty, nothing is added.</p>
            <label for="day_new" class="mt-2 mb-1 block text-sm">Days after email 1</label>
            <input id="day_new" name="day_new" type="number" min="1" max="60" value="{{ old('day_new') }}" class="mb-2 w-24 rounded border border-slate-300 px-3 py-2">
            <label for="body_new" class="mb-1 block text-sm">Text</label>
            <textarea id="body_new" name="body_new" rows="7" maxlength="20000" class="w-full rounded border border-slate-300 px-3 py-2 font-mono text-sm">{{ old('body_new') }}</textarea>
        </details>
    </section>

    <button class="rounded bg-sky-700 px-4 py-2 font-medium text-white hover:bg-sky-800">Save {{ $setName }} emails</button>
</form>
@endsection
