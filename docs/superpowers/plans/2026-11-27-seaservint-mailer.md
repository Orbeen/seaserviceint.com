# Seaserv Email Automation Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** A web tool at https://email.seaservint.com/ that sends a three-email sequence to each lead from Gmail or the office mailbox, and shows and answers replies.

**Architecture:** One Laravel app, no queue. A cron entry runs the scheduler: `mail:send` every minute, `mail:sync` every five. Both mailboxes sit behind one `MailTransport` interface, so sending and reply rules are tested against a fake.

**Tech Stack:** PHP 8.3, Laravel 13, Blade, Tailwind (Vite), MySQL (SQLite `:memory:` in tests), `webklex/php-imap` ^6.2, Gmail REST API through Laravel `Http`.

**Spec:** `docs/superpowers/specs/2026-11-27-seaservint-mailer-design.md`

## Global Constraints
- `php: ^8.3`; run `composer config platform.php 8.3.0` (local PHP is 8.5). No dependency beyond the Laravel skeleton and `webklex/php-imap`.
- Timezone `Asia/Dhaka`. "Today" and daily limits use it.
- Days `0, 2, 4` from email 1, editable. Daily limit `40` per mailbox. At least `3` minutes between sequence emails of one mailbox.
- Lead statuses: `active, replied, finished, bounced, unsubscribed, stopped`.
- Secrets live in `.env` (office password, Google client) or an `encrypted` cast column (Gmail refresh token). Never in git, logs, error text or URLs.
- Mail content from outside is shown only through escaped Blade (`{{ }}`). Never `{!! !!}`.
- All pages need login, except `/login` and `/unsubscribe/{token}`.
- No `proc_open`: schedule with `Schedule::call(...)`, not `Schedule::command`.
- Paths contain a space: quote `"C:\dev\seaservint email"`.
- Commit per task on `main`. Do not push without the owner's go-ahead.

## Review Focus
1. Reply lands in Spam: it must still stop the sequence (Tasks 5, 6).
2. "Delivery delayed" notice or out-of-office: must not mark the lead bounced or stop it (Task 4).
3. Cron was down for a week: each lead gets one email on restart, then the normal gaps, never emails 2 and 3 together (Task 3).
4. Name or company containing line breaks or `{{...}}`: rejected or printed literally, never a new header or second substitution (Tasks 2, 3).
5. Wrong Google account picked at "Connect Gmail": refused, nothing stored (Task 6).

## File Structure
```
app/Models/            Mailbox, SequenceStep, Lead, Message
app/Enums/             LeadStatus, MessageStatus
app/Leads/             MailboxPicker, CreateLead
app/Sequence/          Renderer, Sender
app/Transport/         MailTransport, Transports, OutgoingMail, SentMail, IncomingMail,
                       FetchResult, MailNotSent, MailOutcomeUnknown, MimeFactory,
                       OfficeTransport, GmailTransport, GmailAuth
app/Replies/           ReplyProcessor, Sync, ManualReply
app/Http/Controllers/  Auth, Dashboard, Lead, Message, Reply, Settings, GmailConnect, Unsubscribe
config/mailboxes.php
resources/views/       layouts/app, auth/login, dashboard, leads/index, replies/{index,show}, settings, unsubscribe
tests/Feature/         one file per task; tests/Support/FakeTransport.php
docs/DEPLOY.md
```

---

### Task 1: App skeleton and login

**Files:** Create the Laravel app at the repo root, `app/Http/Controllers/AuthController.php`, `routes/web.php`, `resources/views/layouts/app.blade.php`, `resources/views/auth/login.blade.php`, `tests/Feature/AuthTest.php`.

**Interfaces — Produces:** route names `login`, `logout`, `dashboard`; command `user:create {email?}` (password from a hidden prompt, or `ADMIN_EMAIL`/`ADMIN_PASSWORD` in env when non-interactive; minimum 12 characters; never printed); layout with nav Dashboard, Leads, Replies, Settings.

- [ ] **Step 1:** `composer create-project laravel/laravel` into a temporary sibling folder, move its contents here (keep `docs/` and `.git/`), set platform PHP, timezone, `QUEUE_CONNECTION=sync`.
- [ ] **Step 2:** Write failing tests in `AuthTest`:
  - `test_guest_is_sent_to_login`: `get('/')->assertRedirect('/login')`
  - `test_valid_login_reaches_dashboard`
  - `test_sixth_failed_login_in_a_minute_is_throttled`: sixth POST `assertStatus(429)`
  - `test_there_is_no_register_page`: `get('/register')->assertNotFound()`
  - `test_user_create_rejects_short_password`
- [ ] **Step 3:** Run `php artisan test --filter=AuthTest`; expect FAIL.
- [ ] **Step 4:** Implement. Login uses `Auth::attempt` with session regeneration and `throttle:5,1`; `URL::forceScheme('https')` in production.
- [ ] **Step 5:** `php artisan test` and `npm run build` pass. Commit `feat: app skeleton and login`.

### Task 2: Data model, templates and adding leads

**Files:** Create four migrations, the models and enums, `config/mailboxes.php`, `app/Leads/*`, `LeadController`, `SettingsController`, views `leads/index`, `settings`, `tests/Feature/LeadTest.php`.

**Interfaces — Produces:**
- `mailboxes`: `key` unique (`office`|`gmail`), `address`, `secret` nullable encrypted, `daily_limit` default 40, `sync_cursor` text nullable, `paused_until`, `last_error`, `last_synced_at`. Seeded by migration. `Mailbox::isConnected(): bool` (office: `config('mailboxes.office.password')` filled; gmail: `secret` filled).
- `sequence_steps`: `position` unique 1–3, `day_offset` (0, 2, 4), `subject` nullable, `body` nullable. Seeded empty. `SequenceStep::allReady(): bool` (three bodies plus step 1 subject).
- `leads`: `email` unique lowercase, `name`, `company` nullable, `send_choice` (`office`|`gmail`|`both`), `mailbox_id`, `status`, `unsubscribe_token` unique 64 chars. `Lead::halt(LeadStatus $status): void` sets status and cancels its `scheduled` messages.
- `messages`: `lead_id`, `mailbox_id`, `direction` (`out`|`in`), `step` nullable, `status`, `due_at`, `claimed_at`, `sent_at`, `received_at`, `read_at`, `attempts`, `is_auto`, `from_address`, `subject`, `body` longText, `message_id` index, `in_reply_to`, `thread_id`, `remote_id`, `error`. Unique `(lead_id, step)` and `(mailbox_id, remote_id)`.
- `MessageStatus`: `scheduled, sending, sent, failed, unknown, cancelled, received`.
- `MailboxPicker::pick(string $choice): Mailbox`; `CreateLead::handle(array $data): Lead`.
- `config/mailboxes.php`: office address/password/SMTP `mail.seaservint.com:465`/IMAP `:993`/`folders`; gmail address/client id/secret; `spacing_minutes=3`, `pause_minutes=15`, `max_attempts=3`.

- [ ] **Step 1:** Write failing tests:
  - `test_new_lead_gets_three_scheduled_emails`: `due_at` = now, now+2 days, now+4 days; statuses `scheduled`; lead `active`
  - `test_both_alternates_between_mailboxes`: four leads give gmail, office, gmail, office (starts with whichever the last `both` lead did not use)
  - `test_both_uses_the_only_connected_mailbox`
  - `test_choosing_an_unconnected_mailbox_is_rejected`
  - `test_duplicate_email_is_rejected_regardless_of_case`: message `This email is already a lead.`
  - `test_our_own_mailbox_address_cannot_be_a_lead`
  - `test_name_with_line_break_is_rejected`
  - `test_lead_cannot_be_added_until_three_emails_are_written`: message `Write the three emails in Settings first.`
  - `test_day_gaps_must_increase`: step 1 fixed at 0, `1 ≤ day2 < day3 ≤ 60`
- [ ] **Step 2:** `php artisan test --filter=LeadTest`; expect FAIL.
- [ ] **Step 3:** Implement. Add form defaults to `both`. `CreateLead` runs in a transaction. Settings edits templates, day gaps and daily limits (1–200); steps 2 and 3 have no subject field.
- [ ] **Step 4:** Tests pass. Commit `feat: leads, templates and mailbox split`.

### Task 3: Sequence sender

**Files:** Create `app/Sequence/Renderer.php`, `app/Sequence/Sender.php`, the `app/Transport` interface, DTOs and exceptions, `tests/Support/FakeTransport.php`, `tests/Feature/SenderTest.php`; modify `routes/console.php`, `routes/web.php` (named `unsubscribe` route, controller in Task 8).

**Interfaces — Produces:**
```php
interface MailTransport {
    public function send(Mailbox $mailbox, OutgoingMail $mail): SentMail; // throws MailNotSent|MailOutcomeUnknown
    public function fetch(Mailbox $mailbox): FetchResult;                 // throws RuntimeException
    public function test(Mailbox $mailbox): void;                         // throws RuntimeException
}
// all DTOs are readonly with these constructor properties
OutgoingMail(string $to, string $subject, string $body, string $messageId, ?string $inReplyTo,
             array $references, ?string $threadId, ?string $unsubscribeUrl)
SentMail(string $messageId, ?string $remoteId, ?string $threadId)
IncomingMail(string $remoteId, ?string $messageId, ?string $threadId, string $from, string $subject,
             string $body, array $referencedIds, CarbonImmutable $receivedAt,
             bool $isAutoReply, bool $isBounce, ?string $bouncedAddress)
FetchResult(array $mails /* IncomingMail[] */, string $cursor)
Transports::for(Mailbox $mailbox): MailTransport   // resolved from the container so tests can replace it
Renderer::render(SequenceStep $step, Lead $lead, ?string $firstSubject): array // ['subject' => , 'body' => ]
Sender::run(): int;  Sender::retry(Message $m): void;  Sender::markSent(Message $m): void
```
Command/closure `mail:send` calls `Sender::run()`, every minute, `withoutOverlapping(10)`.

- [ ] **Step 1:** Write failing tests:
  - `test_placeholders`: `{{name}}` empty prints `there`, `{{company}}` empty prints `your company`; a name of `{{company}}` prints literally (single `strtr`)
  - `test_body_ends_with_unsubscribe_link`: `To stop these emails: {url}`
  - `test_first_email_goes_on_next_run`
  - `test_followups_go_on_day_2_and_4_and_thread`: subject `Re: <first subject>`, `inReplyTo` = previous message id, same `threadId`; lead `finished` after email 3
  - `test_week_of_downtime_sends_one_email_then_keeps_gaps`
  - `test_followup_waits_if_previous_step_not_sent`
  - `test_daily_limit_holds_the_rest_until_midnight`
  - `test_three_minutes_between_sends_per_mailbox`
  - `test_halted_lead_gets_nothing`
  - `test_two_runs_cannot_send_one_step_twice`: claim already taken, fake receives 0 sends
  - `test_not_sent_is_rescheduled_pauses_mailbox_and_fails_after_three`
  - `test_unknown_outcome_is_flagged_and_never_retried`
  - `test_row_stuck_in_sending_for_10_minutes_becomes_unknown`
  - `test_followup_is_skipped_when_reply_check_fails`: fake `fetch` throws, nothing sent
  - `test_template_edit_applies_to_unsent_email`
- [ ] **Step 2:** `php artisan test --filter=SenderTest`; expect FAIL.
- [ ] **Step 3:** Implement `Sender::run()`. Per connected, unpaused mailbox, at most one send per run, in this order: mark stale `sending` rows `unknown`; check limit and spacing (count by `claimed_at`, statuses `sending|sent|unknown`, sequence rows only); take the oldest due row whose lead is `active` and whose previous step is `sent`; for step > 1 run `Sync::run($mailbox)` (in this task it only calls `fetch` and lets exceptions through; Task 4 adds processing) and re-read; claim with one conditional update `scheduled → sending`; re-check the lead; render; send; record. Next step: `due_at = max(firstSentAt + nextOffset days, thisSentAt + (nextOffset - thisOffset) days)`. `messageId` is `<uuid@seaservint.com>`.
- [ ] **Step 4:** Tests pass. Commit `feat: sequence sender`.

### Task 4: Reply and bounce processing

**Files:** Create `app/Replies/ReplyProcessor.php`, `app/Replies/Sync.php`, `tests/Feature/ReplyTest.php`; modify `routes/console.php`.

**Interfaces — Consumes:** `IncomingMail`, `FetchResult`, `Transports`, `Lead::halt`. **Produces:** `ReplyProcessor::process(Mailbox $m, IncomingMail $mail): ?Message`; `Sync::run(Mailbox $m): void`. `mail:sync` every five minutes.

- [ ] **Step 1:** Write failing tests:
  - `test_reply_stops_sequence_and_is_unread`
  - `test_matches_by_referenced_id_then_thread_then_sender` (reply from a colleague's address in the thread counts)
  - `test_unrelated_mail_is_not_stored`
  - `test_own_outgoing_mail_is_ignored`
  - `test_same_mail_twice_is_stored_once`
  - `test_out_of_office_is_stored_but_sequence_continues`
  - `test_hard_bounce_marks_lead_bounced` (matched by thread or `bouncedAddress`)
  - `test_delay_notice_does_not_bounce`
  - `test_reply_after_finished_marks_replied`; `test_unsubscribed_lead_stays_unsubscribed`
  - `test_failed_fetch_keeps_the_old_cursor`
- [ ] **Step 2:** `php artisan test --filter=ReplyTest`; expect FAIL.
- [ ] **Step 3:** Implement. Transports set `isBounce` only for permanent failures. `Sync` saves `cursor` and `last_synced_at` only after every mail is processed, and stores `last_error` on failure.
- [ ] **Step 4:** Tests pass. Commit `feat: reply and bounce processing`.

### Task 5: Office mailbox (SMTP and IMAP)

**Files:** Create `app/Transport/MimeFactory.php`, `app/Transport/OfficeTransport.php`, `app/Transport/IncomingClassifier.php`, `tests/Feature/OfficeTransportTest.php`; modify `config/mail.php` (mailer `office`), `composer.json`, `.env.example`.

**Interfaces — Produces:** `MimeFactory::make(string $from, OutgoingMail $mail): Symfony\Component\Mime\Email`; `IncomingClassifier::classify(string $from, string $subject, array $headers, string $body): array{isAutoReply: bool, isBounce: bool, bouncedAddress: ?string}` (also used by Task 6).

- [ ] **Step 1:** Write failing tests:
  - `test_mime_has_message_id_threading_and_unsubscribe_headers`: `Message-ID`, `In-Reply-To`, `References`, `List-Unsubscribe: <url>`, `List-Unsubscribe-Post: List-Unsubscribe=One-Click`
  - `test_header_values_with_line_breaks_are_refused`
  - Classifier cases: `Auto-Submitted: auto-replied` → auto; `X-Autoreply` → auto; `Precedence: auto_reply` → auto; mailer-daemon with `Status: 5.1.1` → bounce with address; `Status: 4.4.7` → neither bounce nor reply (`isAutoReply`)
  - `test_smtp_errors_are_classified`: connect/auth failure and 4xx/5xx reply → `MailNotSent`; any other transport error → `MailOutcomeUnknown`
  - `test_fetch_reads_inbox_and_spam_folders` with a mocked IMAP client
- [ ] **Step 2:** `php artisan test --filter=OfficeTransportTest`; expect FAIL.
- [ ] **Step 3:** Implement. Send through `Mail::mailer('office')->getSymfonyTransport()`; then append a copy to the IMAP Sent folder, logging and ignoring failure. Fetch each configured folder (`OFFICE_IMAP_FOLDERS`, default `INBOX,INBOX.spam`) by UID above the cursor (JSON `{folder: {validity, uid}}`); first run or changed validity reads the last day. Leave messages unread. `test()` logs in to both SMTP and IMAP.
- [ ] **Step 4:** Tests pass. Commit `feat: office mailbox transport`.

### Task 6: Gmail connection, send and fetch

**Files:** Create `app/Transport/GmailAuth.php`, `app/Transport/GmailTransport.php`, `GmailConnectController`, `tests/Feature/GmailTest.php`; modify `routes/web.php`, settings view.

**Interfaces — Produces:** routes `gmail.connect`, `gmail.callback`; `GmailAuth::accessToken(Mailbox $m): string` (cached 50 minutes).

- [ ] **Step 1:** Write failing tests with `Http::fake`:
  - `test_connect_asks_for_offline_send_and_read`: scopes `gmail.send` and `gmail.readonly`, `access_type=offline`, `prompt=consent`, random `state`
  - `test_callback_with_wrong_state_is_rejected`
  - `test_wrong_google_account_is_refused` (profile address ≠ configured; `secret` stays null)
  - `test_revoked_token_disconnects_mailbox` (`invalid_grant` → `secret` null, `last_error` set)
  - `test_send_reads_back_the_real_message_id`; `test_failed_read_back_still_counts_as_sent`
  - `test_4xx_is_not_sent_and_5xx_or_timeout_is_unknown`
  - `test_fetch_includes_spam_and_decodes_plain_text` (`includeSpamTrash=true`, query `after:<cursor-3600> -in:sent -in:drafts -in:chats`, all pages; html-only mail converted with `strip_tags`)
- [ ] **Step 2:** `php artisan test --filter=GmailTest`; expect FAIL.
- [ ] **Step 3:** Implement. Reference for HTTP and error handling: `C:\dev\backlink-tool-260526\app\Services\GmailService.php` (auth differs: refresh token, not service account). `raw` is base64url of the MIME string. Cursor is the newest `internalDate` in seconds.
- [ ] **Step 4:** Tests pass. Commit `feat: gmail transport`.

### Task 7: Replies tab and answering

**Files:** Create `app/Replies/ManualReply.php`, `ReplyController`, views `replies/index`, `replies/show`, `tests/Feature/RepliesPageTest.php`.

**Interfaces — Produces:** `ManualReply::send(Lead $lead, string $body): Message`; routes `replies.index`, `replies.show`, `replies.store`.

- [ ] **Step 1:** Write failing tests:
  - `test_list_shows_leads_with_real_replies_unread_first`
  - `test_opening_a_thread_marks_it_read`
  - `test_script_in_a_reply_is_escaped`
  - `test_answer_uses_the_receiving_mailbox_sender_and_thread` (`Re:` not doubled)
  - `test_same_answer_within_a_minute_is_not_sent_twice`
  - `test_failed_answer_keeps_the_typed_text_and_shows_why`
  - `test_answer_does_not_count_against_the_daily_limit`
- [ ] **Step 2:** `php artisan test --filter=RepliesPageTest`; expect FAIL.
- [ ] **Step 3:** Implement. Answer goes to the newest real inbound message's sender, from its mailbox; no unsubscribe link on manual answers; body required, max 20000.
- [ ] **Step 4:** Tests pass, `npm run build`. Commit `feat: replies tab`.

### Task 8: Unsubscribe, lead actions, dashboard and mailbox tests

**Files:** Create `UnsubscribeController`, `MessageController`, `DashboardController`, views `unsubscribe`, `dashboard`, `tests/Feature/ControlTest.php`; modify leads and settings views, `bootstrap/app.php` (CSRF exception for `unsubscribe/*`).

- [ ] **Step 1:** Write failing tests:
  - `test_opening_unsubscribe_link_changes_nothing`; `test_posting_it_unsubscribes_and_cancels`; `test_unknown_token_is_404`
  - `test_stop_button_cancels_remaining_emails`
  - `test_retry_and_mark_sent_for_failed_or_unknown_only` (mark sent schedules the next step)
  - `test_dashboard_counts_active_sent_today_waiting_replies_and_failures`
  - `test_dashboard_warns_when_a_mailbox_is_disconnected_or_not_synced_for_30_minutes`
- [ ] **Step 2:** `php artisan test --filter=ControlTest`; expect FAIL.
- [ ] **Step 3:** Implement. Unsubscribe route throttled `10,1`. Retry on `unknown` asks for confirmation ("It may already have been delivered"). Settings gets a Test button per mailbox calling `MailTransport::test`. Leads list is paginated with a status filter.
- [ ] **Step 4:** Full `php artisan test` passes; check each page in the browser at desktop and 375 px. Commit `feat: unsubscribe, controls and dashboard`.

### Task 9: Deploy and live check

**Files:** Create `docs/DEPLOY.md`, `public/.htaccess` HTTPS redirect.

- [ ] **Step 1:** Write `DEPLOY.md`: choose PHP 8.3 for the subdomain; point its document root at `public/`; MySQL database; `.env` keys; Google Cloud steps (Gmail API, OAuth client, redirect `https://email.seaservint.com/gmail/callback`, publish "In production"); `composer install --no-dev` and `npm run build` locally then upload if there is no Terminal; one-time cron for `migrate --force` and `user:create`, then remove `ADMIN_PASSWORD`; permanent cron `* * * * * php artisan schedule:run`.
- [ ] **Step 2:** With the owner: deploy, then check `https://email.seaservint.com/.env` and `/composer.json` return 404 or 403.
- [ ] **Step 3:** Both mailbox tests pass in Settings.
- [ ] **Step 4:** Using only the owner's test addresses, set days to 0, 1, 2: confirm threading in the inbox, a reply stops the sequence and can be answered, unsubscribe works, a bad address shows as bounced. Restore days 0, 2, 4.
- [ ] **Step 5:** Commit `docs: deployment guide`; push only after the owner agrees.
