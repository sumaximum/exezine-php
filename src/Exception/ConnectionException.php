<?php

declare(strict_types=1);

namespace Maxfi\Exception;

/**
 * No HTTP response was received: DNS failure, refused connection, TLS error or timeout.
 *
 * When {@see wasRequestSent()} is true the operation may have been performed by
 * MAXFI. Repeat it with the SAME Idempotency-Key (the client does this for you on
 * idempotent requests), or check the result with a GET before acting again.
 */
class ConnectionException extends MaxfiException
{
    /** @var bool */
    private $requestSent;

    /** @var bool */
    private $timeout;

    public function __construct(string $message, bool $requestSent = true, bool $timeout = false, ?\Throwable $previous = null)
    {
        parent::__construct($message, $timeout ? 'timeout' : 'connection_error', null, null, $previous);
        $this->requestSent = $requestSent;
        $this->timeout = $timeout;
    }

    /** False only when the request certainly never reached MAXFI. */
    public function wasRequestSent(): bool
    {
        return $this->requestSent;
    }

    public function isTimeout(): bool
    {
        return $this->timeout;
    }
}
