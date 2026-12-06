@php($badge = ['pending' => 'bg-slate-100 text-slate-700', 'searching' => 'bg-blue-100 text-blue-700', 'done' => 'bg-emerald-100 text-emerald-700', 'error' => 'bg-red-100 text-red-700'][$run->status] ?? 'bg-slate-100 text-slate-700')
<span data-kw-status-badge class="rounded-full px-2 py-0.5 text-xs font-medium {{ $badge }}">{{ ucfirst($run->status) }}</span>
@if ($run->status === 'error' && $run->last_error)
    <span class="mt-1 block max-w-xs text-xs text-red-700">{{ $run->last_error }}</span>
@endif
@if ($run->user)
    <span class="mt-1 block text-xs text-slate-500">by {{ $run->user->name }}</span>
@endif
