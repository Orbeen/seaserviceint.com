@php($active = $path === '/' ? request()->is('/') : request()->is(ltrim($path, '/'), ltrim($path, '/').'/*') || ($path === '/inbox' && request()->is('replies*')))
<a href="{{ url($path) }}" @class(['font-medium text-sky-700' => $active, 'text-slate-600 hover:text-slate-900' => ! $active]) @if ($active) aria-current="page" @endif>{{ $label }}</a>
