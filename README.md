# Seaserv Mailer

Email sequences for https://email.seaservint.com/: add a lead, and it gets three emails
(days 0, 2 and 4) from `seaservint@gmail.com` or `office@seaservint.com`. A reply, bounce or
unsubscribe stops the sequence; replies show on the Replies tab and can be answered there.

- Design: `docs/superpowers/specs/2026-11-27-seaservint-mailer-design.md`
- Deploying to cPanel: `docs/DEPLOY.md`

## Local work
```
composer install
npm install && npm run build
php artisan migrate
php artisan db:seed --class=DemoSeeder   # local demo data; login is in the seeder
php artisan serve
php artisan test
```

## How it runs
Cron calls `php artisan schedule:run` every minute: `mail:send` (due emails, one per mailbox
per run, 3 minutes apart, daily limit per mailbox) and `mail:sync` every 5 minutes (replies and
bounces). Both can also be run by hand. Code map: `app/Sequence` (sending), `app/Replies`
(reading and answering), `app/Transport` (Gmail API and office SMTP/IMAP).
