{{-- Retry / Mark as sent for one failed or unclear sequence email ($m). --}}
<span class="inline-flex flex-wrap items-center gap-2">
    <form method="POST" action="{{ route('messages.retry', $m) }}"
          @if ($m->status->value === 'unknown') onsubmit="return confirm('This email may already have been delivered. Check the Sent folder first. Send it again?')" @endif>
        @csrf
        <button class="rounded border border-slate-300 px-2 py-0.5 text-xs hover:bg-slate-100">Retry</button>
    </form>
    <form method="POST" action="{{ route('messages.markSent', $m) }}">
        @csrf
        <button class="rounded border border-slate-300 px-2 py-0.5 text-xs hover:bg-slate-100">Mark as sent</button>
    </form>
</span>
