# Deploying Seaserv Mailer to email.seaservint.com

The host is cPanel with LiteSpeed (139.180.187.142). SSH is closed, so the app is
built on a computer and uploaded. Setup commands run once through a temporary cron job.

## 1. cPanel preparation
1. **Domains → email.seaservint.com**: set the document root to `seaservint-email/public`
   (the app folder sits next to `public_html`, not inside it).
2. **MultiPHP Manager**: choose **PHP 8.3 or newer** for email.seaservint.com.
   Needed extensions (usually on): openssl, pdo_mysql, mbstring, fileinfo, curl, ctype, tokenizer, xml.
3. **MySQL Databases**: create a database and a user with all privileges on it.
4. **Email Accounts**: confirm `office@seaservint.com` exists. Open Webmail once and note the
   spam folder's name (usually `INBOX.spam` or `INBOX.Junk`) and the sent folder (`INBOX.Sent`).
5. **SSL/TLS Status**: confirm AutoSSL covers email.seaservint.com (the current certificate ends 8 Jan 2027).

## 2. Google Cloud (for seaservint@gmail.com)
1. Sign in to https://console.cloud.google.com as seaservint@gmail.com and create a project.
2. **APIs & Services → Library**: enable **Gmail API**.
3. **OAuth consent screen**: type External, app name "Seaserv Mailer", support email seaservint@gmail.com.
   Add scopes `gmail.send` and `gmail.readonly`.
4. **Publish the app** ("In production"). In "Testing" Google ends the sign-in every 7 days.
   Google shows an "unverified app" warning; as the owner you can continue past it.
5. **Credentials → Create OAuth client ID**: type Web application, authorised redirect URI
   `https://email.seaservint.com/gmail/callback`. Keep the client ID and secret for `.env`.

## 3. Build on your computer
```
composer install --no-dev --optimize-autoloader
npm ci
npm run build
php artisan key:generate --show
```
Copy the key that the last command prints. Zip the folder **without** `.env`, `node_modules`,
`tests`, `.git`, `.superpowers`, `.claude`, `storage/logs/*` and `database/database.sqlite`.

## 4. Upload and configure
1. **File Manager**: upload the zip next to `public_html`, extract it to `seaservint-email`.
2. Copy `.env.example` to `.env` inside that folder and set:
```
APP_NAME="Seaserv Mailer"
APP_ENV=production
APP_DEBUG=false
APP_KEY=<the key from step 3>
APP_URL=https://email.seaservint.com
LOG_LEVEL=warning
DB_CONNECTION=mysql
DB_HOST=localhost
DB_PORT=3306
DB_DATABASE=<database>
DB_USERNAME=<database user>
DB_PASSWORD=<database password>
SESSION_DRIVER=database
SESSION_SECURE_COOKIE=true
CACHE_STORE=database
QUEUE_CONNECTION=sync
OFFICE_PASSWORD=<office@ mailbox password>
OFFICE_IMAP_FOLDERS=INBOX,INBOX.spam
GOOGLE_CLIENT_ID=<from Google Cloud>
GOOGLE_CLIENT_SECRET=<from Google Cloud>
ADMIN_EMAIL=<your login email>
ADMIN_PASSWORD=<at least 12 characters>
```
3. Make `storage` and `bootstrap/cache` writable (permissions 755 on folders, 644 on files is normal on cPanel).
4. Never change `APP_KEY` later: the Gmail sign-in is encrypted with it (if it changes, press Connect Gmail again).

## 5. One-time setup through cron
cPanel **Cron Jobs** → add, "Once per minute", with the PHP 8.3 path
(`/opt/cpanel/ea-php83/root/usr/bin/php` on most cPanel servers; ask the host if unsure):
```
cd /home/<cpanel-user>/seaservint-email && /opt/cpanel/ea-php83/root/usr/bin/php artisan migrate --force && /opt/cpanel/ea-php83/root/usr/bin/php artisan user:create --no-interaction && /opt/cpanel/ea-php83/root/usr/bin/php artisan config:cache && /opt/cpanel/ea-php83/root/usr/bin/php artisan route:cache && /opt/cpanel/ea-php83/root/usr/bin/php artisan view:cache > /home/<cpanel-user>/setup.log 2>&1
```
After one minute, open `setup.log`, check it ends without errors, then **delete this cron job**
and **remove `ADMIN_EMAIL` and `ADMIN_PASSWORD` from `.env`**. Run the cache commands again
(same way) whenever `.env` changes.

## 6. The permanent cron job
```
* * * * * cd /home/<cpanel-user>/seaservint-email && /opt/cpanel/ea-php83/root/usr/bin/php artisan schedule:run >> /dev/null 2>&1
```
This sends due emails every minute and checks both mailboxes for replies every 5 minutes.
If the host only allows a cron every 5 minutes, emails still go but the 3-minute spacing becomes 5.

## 7. Check it
1. `https://email.seaservint.com/.env` and `/composer.json` must show 404 or 403.
2. `http://email.seaservint.com` must redirect to https.
3. Sign in. **Settings → Connect Gmail**, choose seaservint@gmail.com.
4. **Settings → Test Office** and **Test Gmail** must both say "sending and reading both work".
5. Write the three emails in Settings.
6. Live test with your own addresses only: set the days to 1 and 2, add two of your addresses
   (one per mailbox). Check: email 1 arrives with an unsubscribe line; the follow-ups arrive in the
   same thread; replying stops the follow-ups and shows on Replies; answering from Replies arrives in
   the same thread; the unsubscribe link works; an address like `nobody-xyz@seaservint.com` shows as
   Bounced. Then set the days back to 2 and 4.
7. Dashboard warns if a mailbox has not been read for 30 minutes: that means the cron job stopped.

## Updating later
Build again (step 3), upload the changed files (never overwrite `.env` or `storage`), then run
`php artisan migrate --force` and the three cache commands once through cron (step 5).
