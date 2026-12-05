<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** The Users list in Settings: an admin adds a login (email + first password). */
class UserController extends Controller
{
    public function store(Request $request): RedirectResponse
    {
        abort_unless($request->user()->is_admin, 403);

        $request->merge(['email' => mb_strtolower(trim((string) $request->input('email')))]);
        $valid = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')],
            'password' => ['required', 'string', 'min:12', 'max:255', 'confirmed'],
            'is_admin' => ['nullable', 'boolean'],
        ], ['email.unique' => 'This email already has a login.']);

        User::create([
            'name' => $valid['name'],
            'email' => $valid['email'],
            'password' => $valid['password'],
            'is_admin' => $request->boolean('is_admin'),
        ]);

        return redirect()->route('settings.other')->with('status', "Login added for {$valid['email']}.");
    }
}
