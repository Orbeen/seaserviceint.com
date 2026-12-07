{{-- One address (a lead) as a table row; needs $lead with messages (steps only), department and mailbox loaded. --}}
{{-- The next email only waits on time once the one before it was sent. --}}
@php($next = $lead->nextEmail())
@php($problems = $lead->messages->filter(fn ($m) => in_array($m->status->value, ['failed', 'unknown'], true)))
<tr class="border-t border-slate-100 align-top">
    <td class="w-8 px-3 py-2"><input type="checkbox" name="ids[]" value="{{ $lead->id }}" form="export_form" aria-label="Export {{ $lead->email ?? $lead->phone }}"></td>
    <td class="px-3 py-2">
        @if ($lead->email)
            <a href="{{ route('leads.show', $lead) }}" class="text-sky-700 underline">{{ $lead->email }}</a>
        @else
            <span class="text-slate-500">No email</span>
        @endif
        @if ($lead->phone)<span class="block text-xs text-slate-500">{{ $lead->phone }}@if ($lead->whatsapp) <span class="text-emerald-700">· WhatsApp</span>@endif</span>@endif
        @if ($lead->email_check)
            <span @class(['block text-xs', 'text-red-700' => $lead->email_check === 'invalid', 'text-emerald-700' => $lead->email_check === 'valid', 'text-slate-500' => $lead->email_check === 'unknown'])
                  title="{{ $lead->email_check_reply }}">{{ ['invalid' => 'Mailbox does not exist', 'valid' => 'Mailbox exists', 'unknown' => 'Mailbox not confirmed'][$lead->email_check] ?? '' }}</span>
        @endif
    </td>
    <td class="px-3 py-2">{{ $lead->name }}@if (! $lead->vessel_call_id && $lead->vessel)<span class="block text-xs text-slate-500">{{ $lead->vessel }}</span>@endif @if (! $lead->vessel_call_id)<span class="block text-xs text-slate-500">{{ $lead->company }}</span>@endif</td>
    <td class="px-3 py-2">{{ $lead->department?->name ?? 'General' }}@if ($lead->phase === 2)<span class="block text-xs font-medium text-violet-700">Phase 2</span>@endif @if ($lead->department_label)<span class="block text-xs text-slate-500">{{ $lead->department_label }}</span>@endif</td>
    <td class="px-3 py-2"><span class="rounded-full px-2 py-0.5 text-xs {{ $lead->status->tone() }}">{{ $lead->status->label() }}</span></td>
    <td class="px-3 py-2">
        @if ($lead->messages->isNotEmpty())
            {{ $lead->messages->where('status.value', 'sent')->count() }} {{ $lead->vessel_call_id ? 'sent, every 2 days through the ETA day' : 'of 3 sent' }}
        @elseif ($lead->email)
            One-off email
        @endif
        @if ($next && $lead->status->value === 'active')
            <span class="block text-xs text-slate-500">Next: email {{ $next->step }}, {{ $next->due_at->format('j M, H:i') }}</span>
        @endif
        @foreach ($problems as $m)
            <span class="mt-1 block text-xs {{ $m->status->value === 'unknown' ? 'text-amber-700' : 'text-red-700' }}">
                Email {{ $m->step }} {{ $m->status->value === 'unknown' ? 'may have been sent' : 'not sent' }}: {{ $m->error }}
            </span>
            <span class="mt-1 block">@include('partials.problem-actions', ['m' => $m])</span>
        @endforeach
    </td>
    <td class="px-3 py-2 text-right">
        <button type="button" data-edit="{{ json_encode(['url' => route('leads.contact', $lead), 'who' => $lead->email ?? $lead->phone] + $lead->only('name', 'company', 'company_imo', 'phone', 'whatsapp', 'address', 'website')) }}"
                class="mb-1 rounded border border-slate-300 px-2 py-0.5 text-xs hover:bg-slate-100">Edit</button>
        @if ($lead->email && ! in_array($lead->status->value, ['unsubscribed', 'bounced'], true))
            <button type="button" data-email="{{ $lead->id }}" data-to="{{ $lead->email }}" class="mb-1 rounded border border-slate-300 px-2 py-0.5 text-xs hover:bg-slate-100">Email</button>
        @endif
        @if ($lead->status->value === 'bounced')
            <form method="POST" action="{{ route('leads.destroy', $lead) }}" onsubmit="return confirm(@js('Delete '.$lead->email.' and its emails? This cannot be undone.'))">
                @csrf
                @method('DELETE')
                <button class="rounded border border-red-200 px-2 py-0.5 text-xs text-red-700 hover:bg-red-50">Delete</button>
            </form>
        @endif
        @if ($lead->status->value === 'active')
            <form method="POST" action="{{ route('leads.stop', $lead) }}" onsubmit="return confirm(@js('Stop all further emails to '.$lead->email.'?'))">
                @csrf
                <button class="rounded border border-slate-300 px-2 py-0.5 text-xs hover:bg-slate-100">Stop</button>
            </form>
        @endif
    </td>
</tr>
