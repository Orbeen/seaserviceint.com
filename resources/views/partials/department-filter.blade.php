{{-- GET form that keeps the page's other filters; needs $departments. --}}
@if ($departments->isNotEmpty())
    @php($current = (string) request('department'))
    <form method="GET" class="mb-3 flex flex-wrap items-center gap-2 text-sm">
        @foreach (request()->except(['department', 'page']) as $key => $value)
            @if (is_string($value)) <input type="hidden" name="{{ $key }}" value="{{ $value }}"> @endif
        @endforeach
        <label for="department_filter">Department</label>
        <select id="department_filter" name="department" onchange="this.form.submit()" class="rounded border border-slate-300 px-2 py-1">
            <option value="">All departments</option>
            @foreach ($departments as $dept)
                <option value="{{ $dept->id }}" @selected($current === (string) $dept->id)>{{ $dept->name }}</option>
            @endforeach
            <option value="none" @selected($current === 'none')>No department</option>
        </select>
        <button class="rounded border border-slate-300 px-2 py-1 hover:bg-slate-100">Filter</button>
    </form>
@endif
