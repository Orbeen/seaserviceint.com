@extends('layouts.app')

@section('title', 'Settings')

@section('content')
<h1 class="mb-4 text-xl font-semibold">Settings</h1>

@if ($departments->isNotEmpty())
    <form method="GET" class="mb-4 flex items-center gap-2 text-sm">
        <label for="set_picker" class="font-medium">Emails to edit</label>
        <select id="set_picker" name="set" onchange="this.form.submit()" class="rounded border border-slate-300 px-2 py-1">
            <option value="">General</option>
            @foreach ($departments as $dept)
                <option value="{{ $dept->id }}" @selected($set?->id === $dept->id)>{{ $dept->name }}{{ $dept->own_emails ? '' : ' (uses General)' }}</option>
            @endforeach
        </select>
        <button class="rounded border border-slate-300 px-2 py-1 hover:bg-slate-100">Show</button>
    </form>
@endif

<form method="POST" action="{{ route('settings.update') }}" class="space-y-6">
    @csrf
    @method('PUT')

    @if ($errors->any())
        <ul class="rounded border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-700" role="alert">
            @foreach ($errors->all() as $error) <li>{{ $error }}</li> @endforeach
        </ul>
    @endif

    <section class="rounded-lg border border-slate-200 bg-white p-4">
        <h2 class="mb-1 font-medium">Emails for {{ $set?->name ?? 'General' }}</h2>
        <input type="hidden" name="set" value="{{ $set?->id }}">
        @if ($set)
            <p class="mb-2 text-sm {{ $setReady ? 'text-emerald-700' : 'text-amber-700' }}">
                {{ $setReady ? "New {$set->name} leads get these emails." : "Not complete: new {$set->name} leads get the General emails until the subject and all three texts are written." }}
                @if ($setInUse) Leads already use these emails, so every field is required. @endif
            </p>
        @else
            <p class="mb-2 text-sm text-slate-500">Leads with no department, or whose department has no emails of its own, get these.</p>
        @endif
        <p class="mb-4 text-sm text-slate-500">You can use <code>@{{recipient}}</code> (the contact person, or "Ocean Line Operations team"), <code>@{{name}}</code>, <code>@{{company}}</code>, <code>@{{department}}</code> and <code>@{{vessel}}</code>.
            Put a part in double square brackets to leave it out when its value is missing: <code>[[@{{vessel}}, ]]</code>. "Dear <code>@{{company}} @{{department}}</code> team," becomes "Dear Ocean Line Operations team,", or "Dear Ocean Line team," when the lead has no department. Emails 2 and 3 are sent as replies in the thread of email 1, with its subject. An unsubscribe line is added at the end.</p>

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

    <section class="rounded-lg border border-slate-200 bg-white p-4">
        <h2 class="mb-3 font-medium">Mailboxes</h2>
        <div class="grid gap-4 sm:grid-cols-2">
            @foreach ($mailboxes as $mb)
                <div class="rounded border border-slate-200 p-3">
                    <p class="font-medium">{{ $mb->label() }} <span class="text-sm font-normal text-slate-500">{{ $mb->address }}</span></p>
                    <p class="mb-2 text-sm {{ $mb->isConnected() ? 'text-emerald-700' : 'text-amber-700' }}">{{ $mb->isConnected() ? 'Connected' : 'Not connected' }}</p>
                    @if ($mb->last_error)
                        <p class="mb-2 text-sm text-red-700">{{ $mb->last_error }}</p>
                    @endif
                    @if ($mb->key === 'gmail')
                        <p class="mb-2 text-sm">
                            <a href="{{ route('gmail.connect') }}" class="font-medium text-sky-700 underline">{{ $mb->isConnected() ? 'Connect Gmail again' : 'Connect Gmail' }}</a>
                        </p>
                        <p class="mb-2 text-xs text-slate-500">Google redirect address: <code>{{ route('gmail.callback') }}</code></p>
                    @else
                        <p class="mb-2 text-xs text-slate-500">Password is set in the server's .env file (OFFICE_PASSWORD).</p>
                    @endif
                    <label for="limit_{{ $mb->key }}" class="mb-1 block text-sm">Sequence emails per day</label>
                    <input id="limit_{{ $mb->key }}" name="limit_{{ $mb->key }}" type="number" min="1" max="200" required
                           value="{{ old('limit_'.$mb->key, $mb->daily_limit) }}" class="w-24 rounded border border-slate-300 px-3 py-2">
                </div>
            @endforeach
        </div>
    </section>

    <button class="rounded bg-sky-700 px-4 py-2 font-medium text-white hover:bg-sky-800">Save settings</button>
</form>

<section class="mt-6 rounded-lg border border-slate-200 bg-white p-4">
    <h2 class="mb-1 font-medium">Departments</h2>
    <p class="mb-3 text-sm text-slate-500">Used in the greeting and to filter Leads and Replies. A department with leads can be renamed but not deleted.</p>
    <ul class="mb-4 space-y-2">
        @forelse ($departments as $dept)
            <li class="flex flex-wrap items-center gap-2">
                <form method="POST" action="{{ route('departments.update', $dept) }}" class="flex items-center gap-2">
                    @csrf
                    @method('PUT')
                    <label for="dept_{{ $dept->id }}" class="sr-only">Name of {{ $dept->name }}</label>
                    <input id="dept_{{ $dept->id }}" name="name" value="{{ $dept->name }}" maxlength="60" required
                           class="w-48 rounded border border-slate-300 px-2 py-1 text-sm">
                    <label for="dept_mb_{{ $dept->id }}" class="text-xs text-slate-500">Sends from</label>
                    <select id="dept_mb_{{ $dept->id }}" name="mailbox" class="rounded border border-slate-300 px-2 py-1 text-sm">
                        <option value="">Takes turns</option>
                        @foreach ($mailboxes as $mb)
                            <option value="{{ $mb->key }}" @selected($dept->mailbox_id === $mb->id)>{{ $mb->label() }}</option>
                        @endforeach
                    </select>
                    <button class="rounded border border-slate-300 px-2 py-1 text-sm hover:bg-slate-100">Save</button>
                </form>
                <span class="text-xs text-slate-500">{{ $dept->leads_count }} {{ Str::plural('lead', $dept->leads_count) }}</span>
                <span class="text-xs {{ $dept->own_emails ? 'text-emerald-700' : 'text-slate-500' }}">{{ $dept->own_emails ? 'Own emails' : 'Uses General' }}</span>
                <a href="{{ route('settings.edit', ['set' => $dept->id]) }}" class="text-xs font-medium text-sky-700 underline">Edit emails</a>
                @if ($dept->leads_count === 0)
                    <form method="POST" action="{{ route('departments.destroy', $dept) }}">
                        @csrf
                        @method('DELETE')
                        <button class="rounded border border-red-200 px-2 py-1 text-sm text-red-700 hover:bg-red-50">Delete</button>
                    </form>
                @endif
            </li>
        @empty
            <li class="text-sm text-slate-500">No departments yet.</li>
        @endforelse
    </ul>
    <form method="POST" action="{{ route('departments.store') }}" class="flex items-center gap-2">
        @csrf
        <label for="new_department" class="sr-only">New department</label>
        <input id="new_department" name="name" placeholder="New department, e.g. Operations" maxlength="60" required
               class="w-64 rounded border border-slate-300 px-2 py-1 text-sm">
        <button class="rounded bg-sky-700 px-3 py-1 text-sm font-medium text-white hover:bg-sky-800">Add</button>
    </form>
</section>

<section class="mt-6 rounded-lg border border-slate-200 bg-white p-4">
    <h2 class="mb-1 font-medium">Test the mailboxes</h2>
    <p class="mb-3 text-sm text-slate-500">Signs in to send and to read, without sending anything.</p>
    <div class="flex flex-wrap gap-3">
        @foreach ($mailboxes as $mb)
            <form method="POST" action="{{ route('settings.test', $mb) }}">
                @csrf
                <button class="rounded border border-slate-300 px-3 py-1.5 text-sm hover:bg-slate-100" @disabled(! $mb->isConnected())>Test {{ $mb->label() }}</button>
            </form>
        @endforeach
    </div>
</section>
@endsection
