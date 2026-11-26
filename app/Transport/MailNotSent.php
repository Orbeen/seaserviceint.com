<?php

namespace App\Transport;

use RuntimeException;

/** The server refused the mail; it was certainly not sent and may be retried. */
class MailNotSent extends RuntimeException {}
