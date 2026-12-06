{{-- The cells Keywords and Keywords KPI share. With $head: the header cells; otherwise the cells of $run.
     Started / Duration: the live timer in keywords/_search-js reads data-kw-started / data-kw-duration / data-elapsed.
     The website counts are live: they change as the checker works through this search's websites. --}}
@php($siteColors = ['kept' => 'text-emerald-700', 'pending' => 'text-slate-600', 'rejected' => 'text-amber-700', 'no_email' => 'text-amber-700', 'failed' => 'text-red-700', 'added' => 'text-sky-700', 'dismissed' => 'text-slate-400'])
@if ($head ?? false)
    <th class="px-3 py-2" title="When Search was pressed.">Started</th>
    <th class="px-3 py-2" title="From pressing Search until the results came back (paused time included).">Duration</th>
    <th class="px-3 py-2" title="Websites the extension found on Google.">Results</th>
    <th class="px-3 py-2" title="New websites this search added to Analyzer. Point at the number for the rest.">Unique</th>
    @foreach (\App\Models\Site::STATUSES as $key => $label)
        <th class="px-3 py-2 {{ $siteColors[$key] }} @if ($loop->first) border-l border-slate-200 @endif" title="This search's websites now in Analyzer's &quot;{{ $label }}&quot; tab.">{{ $label }}</th>
    @endforeach
@else
    @php($elapsed = $run->status === 'searching' ? $run->elapsed() : null)
    <td class="whitespace-nowrap px-3 py-2 text-xs" data-kw-started>
        @if ($run->started_at){{ $run->started_at->format('j M Y') }}<span class="block text-slate-500">{{ $run->started_at->format('g:i A') }}</span>@else — @endif
    </td>
    <td class="whitespace-nowrap px-3 py-2 text-xs" data-kw-duration @if ($elapsed !== null) data-elapsed="{{ $elapsed }}" @endif>
        @if ($run->status === 'searching')<span class="text-blue-700">{{ $elapsed === null ? '…' : \App\Models\KeywordRun::formatDuration($elapsed) }}</span>@else{{ \App\Models\KeywordRun::formatDuration($run->duration_seconds) }}@endif
    </td>
    <td class="px-3 py-2">{{ $run->results_count ?? '—' }}</td>
    <td class="px-3 py-2">
        @if ($run->ingest_report)<span title="{{ \App\Analyzer\Ingest::describe($run->ingest_report) }}" class="cursor-help border-b border-dotted border-slate-400">{{ $run->added_count }}</span>@else{{ $run->added_count ?? '—' }}@endif
    </td>
    @php($total = array_sum($run->siteCounts))
    @foreach (\App\Models\Site::STATUSES as $key => $label)
        @php($n = $run->siteCounts[$key] ?? 0)
        <td class="whitespace-nowrap px-3 py-2 {{ $siteColors[$key] }} @if ($loop->first) border-l border-slate-100 @endif">
            @if ($n)<a href="{{ route('analyzer.index', ['status' => $key, 'run' => $run->id]) }}" class="hover:underline">{{ $n }}</a> <span class="text-xs opacity-70">({{ round($n / $total * 100) }}%)</span>@else — @endif
        </td>
    @endforeach
@endif
