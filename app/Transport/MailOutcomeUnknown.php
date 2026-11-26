<?php

namespace App\Transport;

use RuntimeException;

/** The connection broke after the mail was handed over; it may have been sent. Never retried automatically. */
class MailOutcomeUnknown extends RuntimeException {}
