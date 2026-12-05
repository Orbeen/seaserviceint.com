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
        <nav class="mx-auto flex max-w-6xl flex-wrap items-center gap-x-5 gap-y-2 px-4 py-3 text-sm">
            <span class="mr-2 font-semibold text-slate-900">SeaServe Mailer</span>
            @php($unreadReplies = \App\Models\Message::where('direction', 'in')->where('is_auto', false)->whereNull('read_at')->count())
            @foreach (['/' => 'Dashboard', '/leads' => 'Leads', '/keywords' => 'Keywords', '/analyzer' => 'Analyzer', '/inbox' => 'Inbox'.($unreadReplies ? " ({$unreadReplies})" : ''), '/settings' => 'Settings'] as $path => $label)
                @php($active = $path === '/' ? request()->is('/') : request()->is(ltrim($path, '/').'*') || ($path === '/inbox' && request()->is('replies*')))
                <a href="{{ url($path) }}" @class(['font-medium text-sky-700' => $active, 'text-slate-600 hover:text-slate-900' => ! $active]) @if ($active) aria-current="page" @endif>{{ $label }}</a>
            @endforeach
            <form method="POST" action="{{ route('logout') }}" class="ml-auto">
                @csrf
                <button class="text-slate-500 hover:text-slate-900">Sign out</button>
            </form>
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
