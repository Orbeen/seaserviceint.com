@extends('layouts.app')

@section('title', 'Sign in')

@section('content')
<div class="mx-auto mt-16 max-w-sm rounded-lg border border-slate-200 bg-white p-6 shadow-sm">
    <h1 class="mb-4 text-lg font-semibold">Sign in</h1>
    <form method="POST" action="{{ url('/login') }}" class="space-y-4">
        @csrf
        <div>
            <label for="email" class="mb-1 block text-sm font-medium">Email</label>
            <input id="email" name="email" type="email" value="{{ old('email') }}" required autofocus autocomplete="username"
                   class="w-full rounded border border-slate-300 px-3 py-2 focus:border-sky-500 focus:outline-none">
            @error('email') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
        </div>
        <div>
            <label for="password" class="mb-1 block text-sm font-medium">Password</label>
            <input id="password" name="password" type="password" required autocomplete="current-password"
                   class="w-full rounded border border-slate-300 px-3 py-2 focus:border-sky-500 focus:outline-none">
        </div>
        <label class="flex items-center gap-2 text-sm"><input type="checkbox" name="remember" value="1"> Keep me signed in</label>
        <button class="w-full rounded bg-sky-700 px-4 py-2 font-medium text-white hover:bg-sky-800">Sign in</button>
    </form>
</div>
@endsection
