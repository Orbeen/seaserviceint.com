{{-- The tab row of Settings: one tab per email sequence, then Other settings. $current is 'general', a department id, 'phase2' or 'other'. --}}
@php($tab = fn (bool $on) => 'border-b-2 px-3 py-2 '.($on ? 'border-sky-700 font-medium text-sky-700' : 'border-transparent text-slate-600 hover:text-slate-900'))
<h1 class="mb-4 text-xl font-semibold">Settings</h1>
<nav class="mb-4 flex flex-wrap gap-1 border-b border-slate-200 text-sm" aria-label="Settings">
    <a href="{{ route('settings.edit') }}" class="{{ $tab($current === 'general') }}" @if ($current === 'general') aria-current="page" @endif>General</a>
    @foreach ($departments as $dept)
        <a href="{{ route('settings.sequence', $dept) }}" class="{{ $tab($current === $dept->id) }}" @if ($current === $dept->id) aria-current="page" @endif>{{ $dept->name }}@unless ($dept->own_emails) <span class="text-xs text-amber-700">(not written, uses General)</span>@endunless</a>
    @endforeach
    <a href="{{ route('settings.phase2') }}" class="{{ $tab($current === 'phase2') }}" @if ($current === 'phase2') aria-current="page" @endif>Phase 2 emails @unless (\App\Models\SequenceStep::allReady(null, 2)) <span class="text-xs text-amber-700">(not written yet)</span>@endunless</a>
    <a href="{{ route('settings.other') }}" class="{{ $tab($current === 'other') }}" @if ($current === 'other') aria-current="page" @endif>Other settings</a>
</nav>

@if ($errors->any())
    <ul class="rounded border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-700" role="alert">
        @foreach ($errors->all() as $error) <li>{{ $error }}</li> @endforeach
    </ul>
@endif

