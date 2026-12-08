@extends('layouts.app')

@section('title', 'Check the sheet')

@section('content')
<h1 class="mb-1 text-xl font-semibold">Check the sheet</h1>
<p class="mb-4 text-sm text-slate-600">Nothing is saved yet.</p>

<section class="mb-4 rounded-lg border border-slate-200 bg-white p-4 text-sm">
    <h2 class="mb-2 font-medium">Will be added</h2>
    <p><strong>{{ count($read['calls']) }}</strong> {{ Str::plural('vessel', count($read['calls'])) }},
        <strong>{{ $read['contacts'] }}</strong> {{ Str::plural('contact', $read['contacts']) }}@if ($read['phoneOnly']) ({{ $read['phoneOnly'] }} with a phone number only: kept, no emails)@endif.</p>
    @if ($read['departments'])
        <p class="mt-2">By department:
            @foreach ($read['departments'] as $name => $n)
                <span class="mr-1 inline-block rounded-full bg-slate-100 px-2 py-0.5 text-xs">{{ $name }} {{ $n }}</span>
            @endforeach
        </p>
    @endif
    @if ($read['newDepartments'])
        <p class="mt-2 text-amber-700">New {{ Str::plural('department', count($read['newDepartments'])) }}, made when you save: {{ implode('; ', $read['newDepartments']) }}.
            They get the General emails until their own are written in Settings.</p>
    @endif
    <p class="mt-2 text-xs text-slate-500">A contact that is already in the same vessel's list is not added twice: it gets this sheet's company, IMO, address, website, country and phone.
        A vessel already listed on the same day keeps one arrival.</p>
</section>

@if ($read['warnings'])
    <section class="mb-4 rounded-lg border border-red-200 bg-red-50 p-4 text-sm text-red-800" role="alert">
        <h2 class="mb-2 font-medium">Check before saving</h2>
        <ul class="list-disc pl-5">
            @foreach ($read['warnings'] as $line) <li>{{ $line }}</li> @endforeach
        </ul>
    </section>
@endif

@if ($read['skipped'])
    <section class="mb-4 rounded-lg border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900">
        <h2 class="mb-2 font-medium">Left out ({{ count($read['skipped']) }})</h2>
        <ul class="max-h-64 list-disc overflow-auto pl-5">
            @foreach ($read['skipped'] as $line) <li>{{ $line }}</li> @endforeach
        </ul>
    </section>
@endif

@if ($read['calls'])
    <div class="mb-4 overflow-x-auto rounded-lg border border-slate-200 bg-white">
        <table class="w-full text-left text-sm">
            <thead class="bg-slate-50 text-xs text-slate-600"><tr><th class="px-3 py-1.5">Vessel</th><th class="px-3 py-1.5">ETA</th><th class="px-3 py-1.5">Company</th><th class="px-3 py-1.5">Contacts</th></tr></thead>
            <tbody>
            @foreach ($read['calls'] as $call)
                <tr class="border-t border-slate-100 align-top">
                    <td class="px-3 py-2 font-medium">{{ $call['vessel'] }}</td>
                    <td class="px-3 py-2 whitespace-nowrap">{{ \Illuminate\Support\Carbon::parse($call['eta'])->format('j M Y, H:i') }}</td>
                    <td class="px-3 py-2">{{ $call['company'] }}</td>
                    <td class="px-3 py-2">
                        @foreach ($call['contacts'] as $c)
                            <span class="block">{{ $c['email'] ?? $c['phone'] }} <span class="text-xs text-slate-500">{{ $c['department'] ?? 'General' }}@if ($c['company']) · {{ $c['company'] }}@endif @if ($c['country']) · {{ $c['country'] }}@endif</span></span>
                        @endforeach
                    </td>
                </tr>
            @endforeach
            </tbody>
        </table>
    </div>
@endif

<form method="POST" action="{{ route('leads.import') }}" class="flex flex-wrap items-center gap-3">
    @csrf
    <input type="hidden" name="confirm" value="1">
    <textarea name="text" class="hidden" aria-hidden="true" tabindex="-1">{{ $text }}</textarea>
    <fieldset class="basis-full rounded-lg border border-slate-200 bg-white p-3 text-sm">
        <legend class="px-1 font-medium">Read as</legend>
        <label class="mr-4"><input type="radio" name="list" value="main" @checked($read['list'] === 'main')> Main Contacts: the Vessels tab</label>
        <label><input type="radio" name="list" value="dept" @checked($read['list'] === 'dept')> Dept Wise Contact: the Companies tab</label>
    </fieldset>
    @if ($read['calls'])
        <button class="rounded bg-sky-700 px-4 py-2 font-medium text-white hover:bg-sky-800">Save and start emails</button>
    @endif
    <a href="{{ route('leads.index') }}" class="text-sm text-sky-700 underline">Cancel</a>
</form>
@endsection
