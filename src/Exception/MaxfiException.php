<?php

declare(strict_types=1);

namespace Maxfi\Exception;

/**
 * Base class for errors raised while talking to the MAXFI API.
 *
 * - {@see getErrorCode()}: machine-readable code (e.g. "IDEMPOTENCY_KEY_REUSED",
 *   "payout_not_found", "connection_error"). Compare against it, not against the message.
 * - {@see getHttpStatus()}: HTTP status of the response, or null when no response arrived.
 * - {@see getRequestId()}: MAXFI request id. Quote it when contacting MAXFI support.
 *
 * {@see \Exception::getCode()} returns the HTTP status (0 when there was none).
 */
class MaxfiException extends \RuntimeException implements ExceptionInterface
{
    /** @var string */
    private $errorCode;

    /** @var int|null */
    private $httpStatus;

    /** @var string|null */
    private $requestId;

    public function __construct(
        string $message,
        string $errorCode,
        ?int $httpStatus = null,
        ?string $requestId = null,
        ?\Throwable $previous = null
    ) {
        parent::__construct($message, $httpStatus ?? 0, $previous);
        $this->errorCode = $errorCode;
        $this->httpStatus = $httpStatus;
        $this->requestId = $requestId;
    }

    public function getErrorCode(): string
    {
        return $this->errorCode;
    }

    public function getHttpStatus(): ?int
    {
        return $this->httpStatus;
    }

    public function getRequestId(): ?string
    {
        return $this->requestId;
    }
}
