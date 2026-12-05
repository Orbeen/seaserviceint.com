# SeaServe Mailer on seaserviceint.com/mailer

## How the server is set up (done 2 Dec 2026)
- VPS 187.127.106.68 (Hostinger, AlmaLinux, CyberPanel + OpenLiteSpeed). SSH:
  `ssh -i ~/.ssh/hostinger_vps_ed25519 -o IdentitiesOnly=yes root@187.127.106.68`. The server hosts many other sites: touch only this app.
- App: `/home/seaserviceint.com/mailer`, owned by `sease5362`. PHP: `/usr/local/lsws/lsphp83/bin/php`; run artisan as
  `sudo -u sease5362 /usr/local/lsws/lsphp83/bin/php artisan ...`.
- Web: `context /mailer/` in `/usr/local/lsws/conf/vhosts/seaserviceint.com/vhost.conf` points at the app's `public/`, plus a vhost rule
  `/mailer` -> `/mailer/`. Backup before the change: `vhost.conf.bak-20261202-mailer`. The website in `public_html` is separate, so deploying the site never touches the app.
- Database: MariaDB `seas_svcmail` (user `seas_svcmail`); the password exists only in the server `.env` (mode 600).
- `.env` holds APP_KEY. Never change it.
- Cron (crontab of sease5362): `* * * * * cd /home/seaserviceint.com/mailer && /usr/local/lsws/lsphp83/bin/php artisan schedule:run >> /dev/null 2>&1`
- Mailbox: only operations@seaserviceint.com (Google Workspace, smtp.gmail.com / imap.gmail.com) in the app's "office" slot. The Gmail and agency slots were deleted from the database after `migrate`; a `migrate:fresh` would bring them back.

## Things only the owner does
1. First admin login (or a forgotten password): `ssh -t -i ~/.ssh/hostinger_vps_ed25519 root@187.127.106.68 "bash /root/seaserviceint-mailer-login.sh"`.
   Logins made this way are admins. Admins add other people under **Settings → Users** (tick "Admin" to let them add people too).
2. Mailbox: in the Google account operations@seaserviceint.com, turn on 2-Step Verification and create an App Password, then
   `ssh -t -i ~/.ssh/hostinger_vps_ed25519 root@187.127.106.68 "bash /root/seaserviceint-mailer-mailbox-password.sh"`
3. Settings: press Test for the mailbox and write the three emails.

## Updating to a new version
Pack the working tree without vendor, `.env` and the local database (`git ls-files -co --exclude-standard` plus `public/build`), upload it,
extract over the app as root, `chown -R sease5362:sease5362`, then as sease5362: `composer install --no-dev --optimize-autoloader`,
`artisan migrate --force`, `config:cache`, `route:cache`, `view:cache`. Check `https://seaserviceint.com/mailer/login` loads and `/mailer/.env` gives 403.

## Keywords and Analyzer (added 5 Dec 2026)
- Upload the new code **including `tools/serp-extension/`** (the Keyword Research page reads two scripts from it), run `npm run build`, then `artisan migrate --force` and clear the config, route and view caches.
- Add `SITE_QUALITY_API_URL` and `SITE_QUALITY_API_KEY` to the server's `.env` (the same checker the backlink tool uses). Until then websites stay "Waiting for check".
- The existing cron line also runs `sites:check` (5 websites a minute).
- Searching needs the SERP Scrapper extension 1.5.5 or newer (it lives in the backlink tool's `tools/serp-extension/`).
