<?php

/*
 * The sending mailboxes: two on the domain's mail server (office, agency) and Gmail. Secrets come from .env only; the Gmail refresh
 * token is stored encrypted in the mailboxes table after "Connect Gmail".
 */
return [
    'office' => [
        'address' => env('OFFICE_ADDRESS', 'operations@seaserviceint.com'),
        'password' => env('OFFICE_PASSWORD'),
        'smtp_host' => env('OFFICE_SMTP_HOST', 'smtp.gmail.com'),
        'smtp_port' => (int) env('OFFICE_SMTP_PORT', 465),
        'imap_host' => env('OFFICE_IMAP_HOST', 'imap.gmail.com'),
        'imap_port' => (int) env('OFFICE_IMAP_PORT', 993),
        'folders' => array_values(array_filter(array_map('trim', explode(',', (string) env('OFFICE_IMAP_FOLDERS', 'INBOX,[Gmail]/Spam'))))),
        'sent_folder' => env('OFFICE_IMAP_SENT_FOLDER', ''),
    ],

    'agency' => [
        'address' => env('AGENCY_ADDRESS', 'agency@seaservint.com'),
        'password' => env('AGENCY_PASSWORD'),
        'smtp_host' => env('AGENCY_SMTP_HOST', 'mail.seaservint.com'),
        'smtp_port' => (int) env('AGENCY_SMTP_PORT', 465),
        'imap_host' => env('AGENCY_IMAP_HOST', 'mail.seaservint.com'),
        'imap_port' => (int) env('AGENCY_IMAP_PORT', 993),
        'folders' => array_values(array_filter(array_map('trim', explode(',', (string) env('AGENCY_IMAP_FOLDERS', 'INBOX,INBOX.spam,INBOX.Junk'))))),
        'sent_folder' => env('AGENCY_IMAP_SENT_FOLDER', 'INBOX.Sent'),
    ],

    'gmail' => [
        'address' => env('GMAIL_ADDRESS', 'seaservint@gmail.com'),
        'client_id' => env('GOOGLE_CLIENT_ID'),
        'client_secret' => env('GOOGLE_CLIENT_SECRET'),
    ],

    // Seconds between two sequence emails from one mailbox: 40 allows about 2000 a day.
    'spacing_seconds' => (int) env('MAIL_SPACING_SECONDS', 40),
    // Minutes a mailbox rests after a send that was refused.
    'pause_minutes' => 15,
    // Refused sends of one email before it is marked failed.
    'max_attempts' => 3,
];
