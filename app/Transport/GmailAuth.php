<?php

namespace App\Transport;

use App\Models\Mailbox;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Google sign-in for seaservint@gmail.com (OAuth "web application" client).
 * A free @gmail.com account cannot use a service account, so the owner
 * signs in once with "Connect Gmail" and we keep the refresh token
 * (encrypted, in mailboxes.secret). Access tokens are cached, encrypted,
 * for just under their lifetime.
 *
 * The Google Cloud app must be "In production": in "Testing" Google expires
 * the refresh token after 7 days.
 */
class GmailAuth
{
    public const SCOPES = 'https://www.googleapis.com/auth/gmail.send https://www.googleapis.com/auth/gmail.readonly';

    public const API = 'https://gmail.googleapis.com/gmail/v1/users/me';

    public const EXPIRED = 'The Gmail sign-in expired or was removed. Connect Gmail again in Settings.';

    private const AUTH_URL = 'https://accounts.google.com/o/oauth2/v2/auth';

    private const TOKEN_URL = 'https://oauth2.googleapis.com/token';

    private const REVOKE_URL = 'https://oauth2.googleapis.com/revoke';

    public static function configured(): bool
    {
        return filled(config('mailboxes.gmail.client_id')) && filled(config('mailboxes.gmail.client_secret'));
    }

    public function authUrl(string $state): string
    {
        return self::AUTH_URL.'?'.http_build_query([
            'client_id' => config('mailboxes.gmail.client_id'),
            'redirect_uri' => route('gmail.callback'),
            'response_type' => 'code',
            'scope' => self::SCOPES,
            'access_type' => 'offline',
            'prompt' => 'consent',
            'include_granted_scopes' => 'true',
            'login_hint' => config('mailboxes.gmail.address'),
            'state' => $state,
        ], '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * Swap the code from Google's redirect for tokens, check the account, keep the refresh token.
     *
     * @throws RuntimeException with a message for the screen
     */
    public function connect(Mailbox $mailbox, string $code): void
    {
        $response = Http::asForm()->timeout(30)->post(self::TOKEN_URL, [
            'code' => $code,
            'client_id' => config('mailboxes.gmail.client_id'),
            'client_secret' => config('mailboxes.gmail.client_secret'),
            'redirect_uri' => route('gmail.callback'),
            'grant_type' => 'authorization_code',
        ]);
        if ($response->failed() || ! is_string($response->json('access_token'))) {
            throw new RuntimeException('Google refused the sign-in: '.self::describe($response));
        }
        $access = $response->json('access_token');
        $refresh = $response->json('refresh_token');

        $profile = Http::withToken($access)->timeout(30)->get(self::API.'/profile');
        $signedInAs = mb_strtolower((string) $profile->json('emailAddress'));
        $expected = mb_strtolower($mailbox->address);
        if ($profile->failed() || $signedInAs !== $expected) {
            $this->revoke($refresh ?: $access);
            throw new RuntimeException($profile->failed()
                ? 'Could not read the Gmail account: '.self::describe($profile)
                : "You signed in as {$signedInAs}. Please connect again and choose {$expected}.");
        }

        if (! is_string($refresh) || $refresh === '') {
            throw new RuntimeException('Google did not give a lasting sign-in. Remove this app at myaccount.google.com/permissions, then connect again.');
        }

        $mailbox->update(['secret' => $refresh, 'last_error' => null]);
    }

    /** @throws RuntimeException */
    public function accessToken(Mailbox $mailbox): string
    {
        if (blank($mailbox->secret)) {
            throw new RuntimeException(self::EXPIRED);
        }
        $key = $this->cacheKey($mailbox);
        $cached = Cache::get($key);
        if (is_string($cached)) {
            try {
                return Crypt::decryptString($cached);
            } catch (Throwable) {
                Cache::forget($key);
            }
        }

        $response = Http::asForm()->timeout(30)->post(self::TOKEN_URL, [
            'client_id' => config('mailboxes.gmail.client_id'),
            'client_secret' => config('mailboxes.gmail.client_secret'),
            'refresh_token' => $mailbox->secret,
            'grant_type' => 'refresh_token',
        ]);
        if ($response->json('error') === 'invalid_grant') {
            $mailbox->update(['secret' => null, 'last_error' => self::EXPIRED]);
            throw new RuntimeException(self::EXPIRED);
        }
        $token = $response->json('access_token');
        if ($response->failed() || ! is_string($token)) {
            throw new RuntimeException('Could not get a Gmail access token: '.self::describe($response));
        }

        Cache::put($key, Crypt::encryptString($token), max(60, (int) $response->json('expires_in', 3600) - 300));

        return $token;
    }

    public function forgetAccessToken(Mailbox $mailbox): void
    {
        Cache::forget($this->cacheKey($mailbox));
    }

    /** "HTTP 400: Invalid To header" — status and Google's message only, never a token or body. */
    public static function describe(Response $response): string
    {
        $message = $response->json('error.message') ?? $response->json('error_description') ?? $response->json('error');

        return 'HTTP '.$response->status().(is_string($message) ? ': '.Str::limit($message, 300) : '');
    }

    private function revoke(?string $token): void
    {
        if (blank($token)) {
            return;
        }
        try {
            Http::asForm()->timeout(10)->post(self::REVOKE_URL, ['token' => $token]);
        } catch (Throwable) {
        }
    }

    private function cacheKey(Mailbox $mailbox): string
    {
        return 'gmail_access:'.$mailbox->id.':'.sha1((string) $mailbox->secret);
    }
}
