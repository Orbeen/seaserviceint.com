{{-- One contact in a role column of the vessel table, or ($bare) in the Companies table, which shows the company itself; needs $lead with messages (steps only) loaded. --}}
@php
    $next = $lead->nextEmail();
    $problem = $lead->messages->first(fn ($m) => in_array($m->status->value, ['failed', 'unknown'], true));
@endphp
<div class="min-w-0 not-first:mt-2 not-first:border-t not-first:border-slate-100 not-first:pt-2">
    @unless ($bare ?? false)
        <p class="truncate font-medium" title="{{ $lead->company }}">{{ $lead->company ?? '—' }}@if ($lead->company_imo) <span class="text-xs font-normal text-slate-500">IMO {{ $lead->company_imo }}</span>@endif</p>
        @if ($lead->country) <p class="truncate text-xs text-slate-500">{{ $lead->country }}</p> @endif
    @endunless
    @if ($lead->email)
        <p class="flex min-w-0 items-center gap-1">
            <a href="{{ route('leads.show', $lead) }}" class="truncate text-sky-700 hover:underline" title="{{ $lead->email }}">{{ $lead->email }}</a>
            <button type="button" data-copy="{{ $lead->email }}" class="shrink-0 rounded px-1 text-xs text-slate-400 hover:bg-slate-100 hover:text-slate-700" aria-label="Copy {{ $lead->email }}">Copy</button>
        </p>
    @endif
    <p class="truncate text-xs text-slate-500" title="{{ $lead->phone }}">{{ $lead->phone ?? 'No phone' }}@if ($lead->whatsapp) <span class="text-emerald-700">· WhatsApp</span>@endif</p>
    <p class="mt-0.5 text-xs text-slate-600">
        <span class="rounded-full px-1.5 py-px {{ $lead->status->tone() }}">{{ $lead->status->label() }}</span>
        @if ($lead->messages->isNotEmpty()) {{ $lead->messages->where('status.value', 'sent')->count() }} sent @endif
        @if ($next && $lead->status->value === 'active') · next {{ $next->due_at->format('j M') }} @endif
    </p>
    @if ($problem)
        <p class="text-xs {{ $problem->status->value === 'unknown' ? 'text-amber-700' : 'text-red-700' }}">Email {{ $problem->step }} {{ $problem->status->value === 'unknown' ? 'may have been sent' : 'not sent' }}: {{ ($bare ?? false) ? 'open the address' : 'open the row' }}</p>
    @endif
</div>
