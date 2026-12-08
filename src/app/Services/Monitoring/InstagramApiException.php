<?php

namespace App\Services\Monitoring;

use RuntimeException;

class InstagramApiException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly bool $authentication = false,
        public readonly bool $rateLimited = false,
        public readonly int $retryAfter = 900,
    ) {
        parent::__construct($message);
    }
}
