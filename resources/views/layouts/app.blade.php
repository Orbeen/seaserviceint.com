<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>@yield('title', 'SeaServe Mailer')</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="min-h-screen bg-slate-50 text-slate-800 antialiased">
@auth
    <header class="border-b border-slate-200 bg-white">
        <nav class="mx-auto flex max-w-6xl flex-wrap items-center gap-x-4 gap-y-2 px-4 py-3 text-sm" aria-label="Main">
            <span class="font-semibold text-slate-900">SeaServe Mailer</span>
            @php($unreadReplies = \App\Models\Message::where('direction', 'in')->where('is_auto', false)->whereNull('read_at')->count())
            @php($waitingKeywords = \App\Models\KeywordRun::whereIn('status', ['pending', 'searching'])->count())
            {{-- Phase 1: people behind vessels coming to Bangladesh. Phase 2: companies abroad, asked to list us as agent. --}}
            @foreach ([
                null => ['/' => 'Dashboard', '/inbox' => 'Inbox'.($unreadReplies ? " ({$unreadReplies})" : '')],
                'Phase 1' => ['/leads?phase=1' => 'Vessel leads'],
                'Phase 2' => ['/leads?phase=2' => 'Agent leads', '/email-finder' => 'Email finder', '/keywords' => 'Keywords'.($waitingKeywords ? " ({$waitingKeywords})" : ''), '/analyzer' => 'Analyzer'],
                'Reports' => ['/keywords-kpi' => 'Keywords KPI', '/analyzer-kpi' => 'Analyzer KPI'],
            ] as $group => $links)
                <div class="flex items-center gap-x-3 border-l border-slate-200 pl-4" @if ($group) role="group" aria-label="{{ $group }}" @endif>
                    @if ($group) <span class="text-xs font-medium uppercase tracking-wide text-slate-400" aria-hidden="true">{{ $group }}</span> @endif
                    @foreach ($links as $path => $label)
                        @include('layouts._navlink')
                    @endforeach
                </div>
            @endforeach
            <div class="ml-auto flex items-center gap-x-3">
                @include('layouts._navlink', ['path' => '/settings', 'label' => 'Settings'])
                <form method="POST" action="{{ route('logout') }}">
                    @csrf
                    <button class="text-slate-500 hover:text-slate-900">Sign out</button>
                </form>
            </div>
        </nav>
    </header>
@endauth
<main class="mx-auto max-w-6xl px-4 py-6">
    @if (session('status'))
        <p class="mb-4 rounded border border-emerald-200 bg-emerald-50 px-3 py-2 text-sm text-emerald-800" role="status">{{ session('status') }}</p>
    @endif
    @if (session('error'))
        <p class="mb-4 rounded border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-800" role="alert">{{ session('error') }}</p>
    @endif
    @yield('content')
</main>
</body>
</html>
