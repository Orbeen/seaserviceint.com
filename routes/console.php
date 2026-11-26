<?php

use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Validator;

/*
 * Create a login, or set a new password for an existing one.
 * Interactive: asks for the password without showing it.
 * Non-interactive (cPanel one-time cron): reads ADMIN_EMAIL and ADMIN_PASSWORD.
 */
Artisan::command('user:create {email?}', function () {
    $interactive = $this->input->isInteractive();
    $email = $this->argument('email') ?? ($interactive ? $this->ask('Email') : env('ADMIN_EMAIL'));
    $password = $interactive ? $this->secret('Password (min 12 characters)') : env('ADMIN_PASSWORD');
    $email = mb_strtolower(trim((string) $email));

    $validator = Validator::make(
        ['email' => $email, 'password' => (string) $password],
        ['email' => ['required', 'email', 'max:255'], 'password' => ['required', 'string', 'min:12', 'max:255']],
    );
    if ($validator->fails()) {
        foreach ($validator->errors()->all() as $error) {
            $this->error($error);
        }

        return 1;
    }

    User::updateOrCreate(['email' => $email], ['name' => strstr($email, '@', true), 'password' => $password]);
    $this->info("Login saved for {$email}.");

    return 0;
})->purpose('Create a login or reset its password');
