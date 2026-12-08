<?php

declare(strict_types=1);

namespace Maxfi\Exception;

/**
 * A webhook failed verification: the signature header is missing or malformed,
 * the signature does not match the raw body and secret, or the body is not a
 * valid MAXFI event. Answer such a request with HTTP 400 and do not process it.
 */
class SignatureVerificationException extends MaxfiException
{
    public function __construct(string $message, string $errorCode = 'invalid_signature')
    {
        parent::__construct($message, $errorCode);
    }
}
