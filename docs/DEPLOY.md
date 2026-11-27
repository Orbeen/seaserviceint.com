# Seaserv Mailer on email.seaservint.com

## How the server is set up (done 27 Nov 2026)
- SSH: `ssh indigo-seaservint` (host indigo.herosite.pro, port 22999, user seaservint; key in `~/.ssh/config`).
- App: `/home/seaservint/seaservint-email`. PHP: `/opt/cpanel/ea-php83/root/usr/bin/php` (the shell's `php` is 7.4).
- The subdomain's document root `/home/seaservint/email.seaservint.com` is a link to `seaservint-email/public`.
  The old folder is kept as `email.seaservint.com.bak-20261127`.
- PHP 8.3 for the subdomain is chosen by the cPanel handler block at the top of
  `seaservint-email/public/.htaccess` (copied from cPanel's MultiPHP setting). It exists only on the
  server, because it would break other hosts. **Keep it when updating.**
- Database: MySQL `seaservint_mailer`, user `seaservint_mailer`; the password exists only in the server `.env` (mode 600).
- `.env` holds APP_KEY. Never change it: the Gmail sign-in is encrypted with it.
- Cron (crontab of seaservint):
  `* * * * * cd /home/seaservint/seaservint-email && /opt/cpanel/ea-php83/root/usr/bin/php artisan schedule:run >> /dev/null 2>&1`
- File modes: folders 755, files 644, `.env` 600. Group-writable folders make the web server answer 500.

## Things only the owner does
1. **Login (or a new password for it):** `ssh -t indigo-seaservint "bash ~/set-login.sh"`
   (asks for the email and a password of at least 12 characters; the password is not shown).
   Use this script, not `artisan user:create` typed by hand: this server can't hide typed input for PHP.
2. **Office mailbox:** `ssh -t indigo-seaservint "bash ~/set-office-password.sh"` (hidden input; saves it in `.env`
   and rebuilds the config cache). For agency@ use `bash ~/set-agency-password.sh`. These scripts live only in
   the server's home folder.
3. **Gmail:** in Google Cloud (signed in as seaservint@gmail.com) enable the Gmail API, add the
   scopes `gmail.send` and `gmail.readonly` on the consent screen, publish the app ("In production"),
   and create an OAuth client of type Web application with redirect URI
   `https://email.seaservint.com/gmail/callback`. Put `GOOGLE_CLIENT_ID` and `GOOGLE_CLIENT_SECRET`
   in `.env`, run the cache command, then press **Settings → Connect Gmail**.
4. **Settings:** press Test for each mailbox (Agency, Gmail, Office), write the three emails.

Cache command (run after every `.env` change):
```
ssh indigo-seaservint "cd seaservint-email && /opt/cpanel/ea-php83/root/usr/bin/php artisan config:cache && /opt/cpanel/ea-php83/root/usr/bin/php artisan route:cache && /opt/cpanel/ea-php83/root/usr/bin/php artisan view:cache"
```

## Updating to a new version
From the project folder on your computer (after `npm run build` and committing):
```
git archive --format=tar.gz -o app.tar.gz HEAD
tar -czf build.tar.gz public/build
scp app.tar.gz build.tar.gz indigo-seaservint:tmp/
ssh indigo-seaservint 'set -e; cd ~/seaservint-email
  cp public/.htaccess ~/tmp/htaccess.keep
  tar -xzf ~/tmp/app.tar.gz && rm -rf public/build && tar -xzf ~/tmp/build.tar.gz
  { sed -n "/^# php -- BEGIN cPanel/,/^# php -- END cPanel/p" ~/tmp/htaccess.keep; echo; cat public/.htaccess; } > ~/tmp/htaccess.new && mv ~/tmp/htaccess.new public/.htaccess
  find . -path ./vendor -prune -o -type d -exec chmod 755 {} + ; find . -path ./vendor -prune -o -type f -exec chmod 644 {} + ; chmod 600 .env
  P=/opt/cpanel/ea-php83/root/usr/bin/php
  $P /usr/local/bin/composer install --no-dev --optimize-autoloader --no-interaction
  $P artisan migrate --force && $P artisan config:cache && $P artisan route:cache && $P artisan view:cache
  rm ~/tmp/app.tar.gz ~/tmp/build.tar.gz'
```
Then check that `https://email.seaservint.com/login` loads and `/.env` gives 403 or 404.

## Live test (your own addresses only)
Set the days to 1 and 2. Add two of your addresses (one per mailbox). Check that email 1 arrives with
an unsubscribe line, the follow-ups arrive in the same thread, a reply stops them and shows on Replies,
an answer from Replies arrives in the thread, and the unsubscribe link works. Set the days back to 2 and 4.

## If something breaks
- 500 with nothing in `storage/logs/laravel.log`: PHP did not start. Check the handler block in
  `public/.htaccess` and the file modes.
- Dashboard says a mailbox was not checked for 30 minutes: the cron job is not running.
- To take the site down: `rm ~/email.seaservint.com && mv ~/email.seaservint.com.bak-20261127 ~/email.seaservint.com`.
