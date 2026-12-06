{{-- A menu link; "/leads?phase=2" is current only on the Leads page showing Phase 2. --}}
@php
    $route = ltrim(strtok($path, '?'), '/');
    parse_str((string) parse_url($path, PHP_URL_QUERY), $query);
    $active = ($route === '' ? request()->is('/') : request()->is($route, $route.'/*') || ($route === 'inbox' && request()->is('replies*')))
        && (! isset($query['phase']) || (string) request()->query('phase') === $query['phase']);
@endphp
<a href="{{ url($path) }}" @class(['font-medium text-sky-700' => $active, 'text-slate-600 hover:text-slate-900' => ! $active]) @if ($active) aria-current="page" @endif>{{ $label }}</a>
