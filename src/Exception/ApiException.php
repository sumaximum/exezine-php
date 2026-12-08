<?php

declare(strict_types=1);

namespace Maxfi\Exception;

use Maxfi\HttpClient\Response;

/**
 * MAXFI answered with an error status (4xx/5xx) or a body that could not be read.
 *
 * Error responses look like `{"error": {"code": "...", "message": "...", "request_id": "..."}}`.
 * {@see fromResponse()} returns the most specific subclass.
 */
class ApiException extends MaxfiException
{
    /** @var array<string, mixed>|null */
    private $error;

    /** @var string */
    private $responseBody;

    /** @var array<string, string> */
    private $responseHeaders;

    /**
     * @param array<string, mixed>|null $error   The decoded `error` object, when present.
     * @param array<string, string>     $headers Lower-case response headers.
     */
    final public function __construct(
        string $message,
        string $errorCode,
        int $httpStatus,
        ?string $requestId,
        ?array $error = null,
        string $responseBody = '',
        array $headers = []
    ) {
        parent::__construct($message, $errorCode, $httpStatus, $requestId);
        $this->error = $error;
        $this->responseBody = $responseBody;
        $this->responseHeaders = $headers;
    }

    /**
     * The decoded `error` object of the response, or null.
     *
     * @return array<string, mixed>|null
     */
    public function getError(): ?array
    {
        return $this->error;
    }

    public function getResponseBody(): string
    {
        return $this->responseBody;
    }

    /**
     * @return array<string, string> Lower-case header names.
     */
    public function getResponseHeaders(): array
    {
        return $this->responseHeaders;
    }

    /**
     * Build the most specific exception for an error response.
     */
    public static function fromResponse(Response $response): self
    {
        $status = $response->getStatusCode();
        $body = $response->getBody();
        $decoded = json_decode($body, true);

        $code = null;
        $message = null;
        $requestId = null;
        $error = null;

        if (\is_array($decoded)) {
            $rawError = $decoded['error'] ?? null;
            if (\is_array($rawError)) {
                /** @var array<string, mixed> $rawError */
                $error = $rawError;
                $code = isset($rawError['code']) && \is_string($rawError['code']) ? $rawError['code'] : null;
                $message = isset($rawError['message']) && \is_string($rawError['message']) ? $rawError['message'] : null;
                $requestId = isset($rawError['request_id']) && \is_string($rawError['request_id']) ? $rawError['request_id'] : null;
            } elseif (\is_string($rawError)) {
                // A few routes answer `{"success": false, "error": "<text>"}`.
                $message = $rawError;
            }
            if ($message === null && isset($decoded['message']) && \is_string($decoded['message'])) {
                $message = $decoded['message'];
            }
            if ($code === null && isset($decoded['code']) && \is_string($decoded['code'])) {
                $code = $decoded['code'];
            }
        }

        $requestId = $requestId ?? $response->getHeader('x-request-id');
        $code = $code ?? self::defaultCode($status);
        $message = $message ?? sprintf('MAXFI API returned HTTP %d.', $status);

        $class = self::classFor($status, $code);

        return new $class($message, $code, $status, $requestId, $error, $body, $response->getHeaders());
    }

    /**
     * @return class-string<ApiException>
     */
    private static function classFor(int $status, string $code): string
    {
        if ($status === 409 && strpos($code, 'IDEMPOTENCY_') === 0) {
            return IdempotencyException::class;
        }
        if ($status === 400 || $status === 410 || $status === 422) {
            return InvalidRequestException::class;
        }
        if ($status === 401) {
            return AuthenticationException::class;
        }
        if ($status === 403) {
            return PermissionException::class;
        }
        if ($status === 404) {
            return NotFoundException::class;
        }
        if ($status === 409) {
            return ConflictException::class;
        }
        if ($status === 429) {
            return RateLimitException::class;
        }
        if ($status >= 500) {
            return ServerException::class;
        }

        return self::class;
    }

    private static function defaultCode(int $status): string
    {
        $codes = [
            400 => 'bad_request',
            401 => 'unauthorized',
            403 => 'forbidden',
            404 => 'not_found',
            409 => 'conflict',
            410 => 'gone',
            429 => 'rate_limited',
        ];
        if (isset($codes[$status])) {
            return $codes[$status];
        }

        return $status >= 500 ? 'server_error' : 'api_error';
    }
}
