<?php

use App\Analyzer\CheckSites;
use App\Enums\LeadStatus;
use App\Leads\AddressCheck;
use App\Models\Lead;
use App\Models\User;
use App\Replies\Sync;
use App\Sequence\Sender;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\Console\Question\Question;

/*
 * Cron runs `php artisan schedule:run` every minute. Schedule::call (not
 * Schedule::command) keeps everything in one PHP process: shared hosting
 * often blocks proc_open.
 */
Schedule::call(fn () => app(Sender::class)->run())->name('mail:send')->everyMinute()->withoutOverlapping(10);

Schedule::call(fn () => app(Sync::class)->runAll())->name('mail:sync')->everyFiveMinutes()->withoutOverlapping(10);

Schedule::call(fn () => app(CheckSites::class)->run())->name('sites:check')->everyMinute()->withoutOverlapping(10);

Schedule::call(fn () => app(AddressCheck::class)->run())->name('leads:check-addresses')->everyMinute()->withoutOverlapping(10);

// Looks only: prints what the mail servers say and saves nothing (the bounced leads with --bounced).
Artisan::command('addresses:check {emails?*} {--bounced}', function (AddressCheck $check) {
    $emails = $this->option('bounced') ? Lead::where('status', LeadStatus::Bounced->value)->pluck('email')->filter()->unique()->all() : $this->argument('emails');
    foreach ($emails as $email) {
        [$result, $reply] = $check->check($email);
        $this->line(str_pad($result, 8).' '.$email.'  '.$reply);
    }
})->purpose('Ask mail servers whether addresses exist, without saving or sending');

Artisan::command('sites:check', function (CheckSites $check) {
    $this->info($check->run().' site(s) checked.');
})->purpose('Check found websites for an email and your words now');

Artisan::command('mail:sync', function (Sync $sync) {
    $sync->runAll();
    $this->info('Mailboxes checked.');
})->purpose('Read new replies and bounces now');

Artisan::command('mail:send', function (Sender $sender) {
    $this->info($sender->run().' email(s) sent.');
})->purpose('Send due sequence emails now');

/*
 * Create an admin login, or set a new password for an existing one (it becomes admin).
 * Interactive: asks for the password without showing it (stops if it can't be hidden).
 * Non-interactive (cPanel one-time cron): reads ADMIN_EMAIL and ADMIN_PASSWORD.
 */
Artisan::command('user:create {email?}', function () {
    $interactive = $this->input->isInteractive();
    $email = $this->argument('email') ?? ($interactive ? $this->ask('Email') : env('ADMIN_EMAIL'));
    // No fallback: where the input can't be hidden (no stty), refuse rather than show the password.
    $hidden = (new Question('Password (min 12 characters)'))->setHidden(true)->setHiddenFallback(false);
    $password = $interactive ? $this->output->askQuestion($hidden) : env('ADMIN_PASSWORD');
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

    User::updateOrCreate(['email' => $email], ['name' => strstr($email, '@', true), 'password' => $password, 'is_admin' => true]);
    $this->info("Login saved for {$email}.");

    return 0;
})->purpose('Create a login or reset its password');
