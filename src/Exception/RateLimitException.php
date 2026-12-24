<?php

declare(strict_types=1);

namespace Bolt\Discussion\Exception;

/**
 * Thrown when one visitor sends too many requests; the API answers with status 429.
 */
class RateLimitException extends ValidationException
{
    public function __construct(
        string $message,
        private readonly int $retryAfter
    ) {
        parent::__construct($message);
    }

    /**
     * Seconds after which the request may be repeated.
     */
    public function getRetryAfter(): int
    {
        return $this->retryAfter;
    }
}
