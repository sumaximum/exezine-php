<?php

declare(strict_types=1);

namespace Maxfi\HttpClient;

/**
 * An HTTP request prepared by the client and handed to a transport.
 *
 * Immutable value object. Header names keep their original case; transports
 * must send them as given.
 */
final class Request
{
    /** @var string */
    private $method;

    /** @var string */
    private $url;

    /** @var array<string, string> */
    private $headers;

    /** @var string|null */
    private $body;

    /** @var float */
    private $timeout;

    /** @var float */
    private $connectTimeout;

    /**
     * @param array<string, string> $headers
     */
    public function __construct(
        string $method,
        string $url,
        array $headers,
        ?string $body,
        float $timeout,
        float $connectTimeout
    ) {
        $this->method = strtoupper($method);
        $this->url = $url;
        $this->headers = $headers;
        $this->body = $body;
        $this->timeout = $timeout;
        $this->connectTimeout = $connectTimeout;
    }

    public function getMethod(): string
    {
        return $this->method;
    }

    public function getUrl(): string
    {
        return $this->url;
    }

    /**
     * @return array<string, string>
     */
    public function getHeaders(): array
    {
        return $this->headers;
    }

    public function getHeader(string $name): ?string
    {
        foreach ($this->headers as $key => $value) {
            if (strcasecmp($key, $name) === 0) {
                return $value;
            }
        }

        return null;
    }

    public function getBody(): ?string
    {
        return $this->body;
    }

    /** Total request timeout in seconds. */
    public function getTimeout(): float
    {
        return $this->timeout;
    }

    /** Connection timeout in seconds. */
    public function getConnectTimeout(): float
    {
        return $this->connectTimeout;
    }
}
