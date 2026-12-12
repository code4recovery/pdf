<?php

namespace App\Exceptions;

use Exception;

/**
 * A meeting feed that couldn't be used. The message is written for the person
 * using the form; the outcome and status are recorded for the usage dashboard.
 */
class FeedException extends Exception
{
    public function __construct(
        string $message,
        public readonly string $outcome,
        public readonly ?int $upstreamStatus = null,
    ) {
        parent::__construct($message);
    }
}
