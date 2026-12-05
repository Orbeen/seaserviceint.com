<?php

namespace App\Http\Controllers;

use App\Models\Mailbox;
use App\Transport\GmailAuth;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Throwable;

/** "Connect Gmail": sends the owner to Google's sign-in and stores the result. */
class GmailConnectController extends Controller
{
    public function connect(Request $request, GmailAuth $auth): RedirectResponse
    {
        if (! GmailAuth::configured()) {
            return $this->back('error', 'Add GOOGLE_CLIENT_ID and GOOGLE_CLIENT_SECRET to the server .env file first.');
        }
        $state = Str::random(40);
        $request->session()->put('gmail_oauth_state', $state);

        return redirect()->away($auth->authUrl($state));
    }

    public function callback(Request $request, GmailAuth $auth): RedirectResponse
    {
        $expected = $request->session()->pull('gmail_oauth_state');
        if (! is_string($expected) || ! is_string($request->query('state')) || ! hash_equals($expected, $request->query('state'))) {
            return $this->back('error', 'The Gmail sign-in could not be verified. Please press Connect Gmail again.');
        }
        if ($request->filled('error')) {
            return $this->back('error', 'Gmail was not connected. Google said: '.Str::limit((string) $request->query('error'), 100));
        }
        $code = $request->query('code');
        if (! is_string($code) || $code === '') {
            return $this->back('error', 'Google did not return a sign-in code. Please try again.');
        }

        try {
            $auth->connect(Mailbox::where('key', 'gmail')->sole(), $code);
        } catch (Throwable $e) {
            return $this->back('error', Str::limit($e->getMessage(), 400));
        }

        return $this->back('status', 'Gmail connected.');
    }

    private function back(string $key, string $message): RedirectResponse
    {
        return redirect()->route('settings.other')->with($key, $message);
    }
}
