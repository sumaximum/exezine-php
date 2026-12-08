<?php

declare(strict_types=1);

namespace Maxfi;

use Maxfi\HttpClient\Response;

/**
 * Metadata of the last successful API response: status code, headers, retries.
 *
 * Get it with {@see MaxfiClient::getLastResponse()}.
 */
final class ApiResponse
{
    /** @var Response */
    private $response;

    /** @var int */
    private $attempts;

    /** @var string|null */
    private $idempotencyKey;

    public function __construct(Response $response, int $attempts, ?string $idempotencyKey)
    {
        $this->response = $response;
        $this->attempts = $attempts;
        $this->idempotencyKey = $idempotencyKey;
    }

    public function getStatusCode(): int
    {
        return $this->response->getStatusCode();
    }

    /**
     * @return array<string, string> Lower-case header names.
     */
    public function getHeaders(): array
    {
        return $this->response->getHeaders();
    }

    public function getBody(): string
    {
        return $this->response->getBody();
    }

    /** MAXFI request id, when the response carried one. */
    public function getRequestId(): ?string
    {
        return $this->response->getHeader('x-request-id');
    }

    /**
     * True when MAXFI answered from its idempotency cache: the operation had
     * already been performed by an earlier request with the same key.
     */
    public function isIdempotentReplay(): bool
    {
        return $this->response->getHeader('idempotent-replay') === 'true';
    }

    /** The Idempotency-Key that was sent, or null for requests without one. */
    public function getIdempotencyKey(): ?string
    {
        return $this->idempotencyKey;
    }

    /** How many HTTP attempts were made (1 = no retries). */
    public function getAttempts(): int
    {
        return $this->attempts;
    }
}
