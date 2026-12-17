<?php

namespace Modules\Ksef\Support;

/**
 * Raised when KSeF answers HTTP 429 with a cooldown longer than the importer
 * is willing to sleep for. The caller should stop the current run and resume
 * after the cooldown instead of retrying every remaining invoice.
 */
class RateLimitedException extends \RuntimeException
{
    public function __construct(string $message, public readonly int $retryAfterSeconds)
    {
        parent::__construct($message);
    }
}
