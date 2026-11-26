<?php

namespace App\Transport;

/**
 * The address itself was refused (no such user, invalid address). Certainly
 * not sent. Unlike other refusals it is about this lead, not the mailbox:
 * the lead is marked bounced and the mailbox keeps sending.
 */
class MailRejected extends MailNotSent {}
