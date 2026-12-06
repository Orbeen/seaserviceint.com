@extends('layouts.app')

@section('title', 'Settings · Other settings')

@section('content')
@include('settings._tabs', ['current' => 'other'])

<form method="POST" action="{{ route('settings.other.update') }}" class="space-y-4">
    @csrf
    @method('PUT')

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
                    <input id="limit_{{ $mb->key }}" name="limit_{{ $mb->key }}" type="number" min="1" max="2000" required
                           value="{{ old('limit_'.$mb->key, $mb->daily_limit) }}" class="w-24 rounded border border-slate-300 px-3 py-2">
                </div>
            @endforeach
        </div>
    </section>

    <section class="rounded-lg border border-slate-200 bg-white p-4">
        <h2 class="mb-1 font-medium">Address check</h2>
        <p class="mb-3 text-sm text-slate-500">Before the first email, the mailer asks each address's mail server whether the mailbox exists (nothing is sent). The answer shows under the address on Leads.</p>
        <label class="flex items-start gap-2 text-sm">
            <input type="checkbox" name="address_check_stops" value="1" @checked(\App\Leads\AddressCheck::stops()) class="mt-0.5">
            <span>Stop leads whose mailbox does not exist. They become Bounced and are never added again. Unclear answers still get emails.</span>
        </label>
    </section>

    <button class="rounded bg-sky-700 px-4 py-2 font-medium text-white hover:bg-sky-800">Save</button>
</form>

<section class="mt-6 rounded-lg border border-slate-200 bg-white p-4">
    <h2 class="mb-1 font-medium">Departments</h2>
    <p class="mb-3 text-sm text-slate-500">Used in the greeting and to filter Leads. A department with leads can be renamed but not deleted.</p>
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
                <a href="{{ route('settings.sequence', $dept) }}" class="text-xs font-medium text-sky-700 underline">Edit emails</a>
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

@if ($users !== null)
<section class="mt-6 rounded-lg border border-slate-200 bg-white p-4">
    <h2 class="mb-1 font-medium">Users</h2>
    <p class="mb-3 text-sm text-slate-500">People who can sign in. Only admins see this list and can add people. Give a new person their password in person or by phone, not by email.</p>
    <ul class="mb-4 space-y-1 text-sm">
        @foreach ($users as $u)
            <li>{{ $u->name }} <span class="text-slate-500">{{ $u->email }}</span>@if ($u->is_admin) <span class="rounded-full bg-sky-50 px-2 py-0.5 text-xs text-sky-800">Admin</span>@endif</li>
        @endforeach
    </ul>
    <form method="POST" action="{{ route('users.store') }}" class="grid max-w-xl gap-2 sm:grid-cols-2">
        @csrf
        <div>
            <label for="user_name" class="mb-1 block text-sm">Name</label>
            <input id="user_name" name="name" value="{{ old('name') }}" maxlength="100" required class="w-full rounded border border-slate-300 px-2 py-1 text-sm">
        </div>
        <div>
            <label for="user_email" class="mb-1 block text-sm">Email</label>
            <input id="user_email" name="email" type="email" value="{{ old('email') }}" maxlength="255" required autocomplete="off" class="w-full rounded border border-slate-300 px-2 py-1 text-sm">
        </div>
        <div>
            <label for="user_password" class="mb-1 block text-sm">Password (min 12 characters)</label>
            <input id="user_password" name="password" type="password" minlength="12" maxlength="255" required autocomplete="new-password" class="w-full rounded border border-slate-300 px-2 py-1 text-sm">
        </div>
        <div>
            <label for="user_password_confirmation" class="mb-1 block text-sm">Same password again</label>
            <input id="user_password_confirmation" name="password_confirmation" type="password" minlength="12" maxlength="255" required autocomplete="new-password" class="w-full rounded border border-slate-300 px-2 py-1 text-sm">
        </div>
        <label class="flex items-center gap-2 text-sm sm:col-span-2">
            <input type="checkbox" name="is_admin" value="1" @checked(old('is_admin'))> Admin (can add other users)
        </label>
        <div class="sm:col-span-2"><button class="rounded bg-sky-700 px-3 py-1 text-sm font-medium text-white hover:bg-sky-800">Add user</button></div>
    </form>
</section>
@endif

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
<form method="POST" action="{{ route('analyzer.settings') }}" class="mt-4 rounded-lg border border-slate-200 bg-white p-4 text-sm">
    @csrf
    @method('PUT')
    <h2 class="mb-3 font-medium">Analyzer</h2>
    <div class="grid gap-4 sm:grid-cols-2">
        <label class="block">Keep a website only if its homepage has one of these words (one per line)
            <textarea name="relevance_words" rows="8" class="mt-1 w-full rounded border border-slate-300 px-3 py-2">{{ \App\Models\Setting::text('relevance_words') }}</textarea>
        </label>
        <label class="block">Blocked websites (one per line)
            <textarea name="blocked_domains" rows="8" class="mt-1 w-full rounded border border-slate-300 px-3 py-2">{{ \App\Models\Setting::text('blocked_domains') }}</textarea>
        </label>
        <label class="block">Websites checked each minute (1 to 50; more is faster but loads the checker)
            <input type="number" name="checker_batch" min="1" max="50" value="{{ \App\Models\Setting::batchSize() }}" class="mt-1 block w-24 rounded border border-slate-300 px-3 py-2">
        </label>
    </div>
    <button class="mt-3 rounded bg-sky-700 px-3 py-1.5 font-medium text-white">Save Analyzer lists</button>
</form>

@endsection
