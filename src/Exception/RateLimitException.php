<?php

declare(strict_types=1);

namespace Maxfi\Exception;

/**
 * Too many requests (HTTP 429). The request was not processed.
 */
class RateLimitException extends ApiException
{
    /** Seconds to wait before retrying, from the Retry-After header, if present. */
    public function getRetryAfter(): ?int
    {
        $value = $this->getResponseHeaders()['retry-after'] ?? null;
        if ($value === null || !ctype_digit(trim($value))) {
            return null;
        }

        return (int) trim($value);
    }
}
