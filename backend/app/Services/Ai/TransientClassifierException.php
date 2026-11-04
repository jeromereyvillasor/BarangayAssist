<?php

namespace App\Services\Ai;

use RuntimeException;

/**
 * The AI service could not answer now (timeout, connection error, HTTP 429
 * or 5xx). The queued job retries it; after the last attempt the failure is
 * recorded with errorCode. The message never contains provider output.
 */
class TransientClassifierException extends RuntimeException
{
    public function __construct(public readonly string $errorCode)
    {
        parent::__construct("AI service unavailable ({$errorCode}).");
    }
}
