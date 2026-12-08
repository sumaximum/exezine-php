<?php

declare(strict_types=1);

namespace Maxfi\Exception;

/**
 * An Idempotency-Key problem (HTTP 409):
 *  - "IDEMPOTENCY_KEY_REUSED": the key was already used for a different request.
 *    Use a new key for a new operation.
 *  - "IDEMPOTENCY_IN_PROGRESS": a request with this key is still running.
 *    Repeat it later with the same key.
 */
class IdempotencyException extends ConflictException
{
    public function isKeyReused(): bool
    {
        return $this->getErrorCode() === 'IDEMPOTENCY_KEY_REUSED';
    }

    public function isInProgress(): bool
    {
        return $this->getErrorCode() === 'IDEMPOTENCY_IN_PROGRESS';
    }
}
