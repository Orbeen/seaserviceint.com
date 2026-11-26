# Seaserv email automation: design (approved 27 Nov 2026, approach A, days 0/2/4)

Site: https://email.seaservint.com/
Mailboxes: `seaservint@gmail.com` (Gmail API), `office@seaservint.com` (domain mail).

## What it does
1. User logs in and adds a lead (email, name, company, send from: Gmail / Office / Both).
2. Email 1 goes out within a minute. Email 2 on day 2. Email 3 on day 4.
3. A reply stops the follow-ups and appears in the **Replies** tab.
4. User answers from the tool, from the same mailbox, in the same email thread.

## Checked on 27 Nov 2026
| Item | Result |
|---|---|
| `email.seaservint.com` | Points to 139.180.187.142, LiteSpeed, empty (404) |
| Hosting panel | Port 2083 open (cPanel). Port 22 (SSH) closed |
| Office mail ports | 465, 587 (send) and 993 (read) open |
| Domain authentication | SPF, DKIM (`default`) and DMARC (`p=none`) records exist |
| Certificate | `*.seaservint.com`, expires 8 Jan 2027 (check auto-renew) |
| PHP | Main website runs 7.4. The new app needs 8.3 or newer (changed from 8.2 while planning: Laravel 13) |

## Approaches
| | Approach | Trade-off |
|---|---|---|
| **A (recommended)** | New small Laravel app on this hosting | Does exactly this; we reuse patterns from the backlink tool |
| B | Module inside the backlink tool | Less setup, but mixes two businesses' data on another domain |
| C | Self-hosted Mautic | Sequences ready-made, but heavy, and no reply-from-tool inbox for these two mailboxes |

## Screens
- **Dashboard:** active leads, sent today, replies waiting, failures.
- **Leads:** list with status (Active, Replied, Finished, Bounced, Unsubscribed, Stopped), add form, stop button.
- **Replies:** unread first, full conversation, reply box.
- **Settings:** three email templates (`{{name}}`, `{{company}}`), day gaps, daily limit per mailbox, mailbox connection test.

## Rules
- **Send from "Both" (confirmed):** leads are split alternately between the two mailboxes; one lead keeps one mailbox for all three emails.
- **Timing (to confirm):** days 0, 2 and 4 counted from email 1. Editable in Settings. If email 2 is late, email 3 moves too (at least 2 days after email 2).
- "Both" is the default choice. If only one mailbox is connected, those leads use it.
- Follow-ups go at the same time of day as email 1. The app uses Bangladesh time; daily limits reset at midnight.
- Template edits apply to every email not yet sent. A missing name prints as "there".
- A reply is matched by its email thread first, then by the lead's address.
- No public sign-up: the login is created once during setup.
- Follow-ups are sent as replies in the first email's thread.
- Daily limit: 40 per mailbox to start, spaced a few minutes apart. Extra mail waits for the next day.
- Stop the sequence on: a reply, a bounce, an unsubscribe, or the Stop button. Automatic out-of-office replies do not stop it.
- Check for replies right before each follow-up, and every 5 minutes.
- Never send the same step twice: reserve the row before sending; if the result is unknown, flag it for the user instead of retrying.
- The same email address cannot be added twice.
- Every sequence email carries an unsubscribe link.

## How it is built
- Laravel + Blade + Tailwind, MySQL, one cPanel cron entry (`schedule:run`).
- Office mail: SMTP through Laravel's mailer, reading by IMAP (`webklex/php-imap`).
- Gmail: Gmail API over plain HTTP with a one-time "Connect Gmail" sign-in (OAuth). The backlink tool's service-account method does not work for `@gmail.com`.
- Gmail may rewrite the `Message-ID`, so read the real one back after sending.
- Tables: `users`, `mailboxes`, `sequence_steps`, `leads`, `messages` (sent, scheduled and received).
- Security: HTTPS only, login rate limit, mailbox secrets encrypted, incoming mail shown as plain text.

## Build order
| Phase | Work | Done when |
|---|---|---|
| 1 | App, login, leads, templates | A lead can be saved with its three scheduled emails |
| 2 | Sending from office, then Gmail | Test addresses receive all three, threaded |
| 3 | Reply and bounce reading, Replies tab, reply box | A test reply stops follow-ups and can be answered |
| 4 | Unsubscribe, limits, dashboard, deploy | Runs on the live site by cron |

Automated tests cover timing, stop rules and no double sending. Live testing uses only your own addresses.

## Needed from you
1. cPanel: PHP 8.3+ for the subdomain, a MySQL database, permission to add a cron job, and whether it offers Terminal or SSH (without it, we upload the built app and run setup through a one-time cron job).
2. A Google Cloud project with the Gmail API and an OAuth client (I will give the steps). Set it to **In production**: in "Testing" the sign-in expires every 7 days. Google shows an "unverified app" warning to you once.
3. The `office@` password, typed by you into the server, never into chat.
4. Subject and text for the three emails.

## Not in version 1
CSV import, open/click tracking, attachments, several user roles, per-lead custom sequences.

## Risks
- Gmail limits a free account to about 500 recipients a day and may suspend it for unsolicited bulk mail. Send to relevant contacts only and keep volume low.
- Cold mail from `office@` can hurt the whole domain's delivery.
- If the host limits cron frequency or outgoing mail per hour, timing slows down.
