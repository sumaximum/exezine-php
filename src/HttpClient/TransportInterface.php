<?php

declare(strict_types=1);

namespace Maxfi\HttpClient;

use Maxfi\Exception\ConnectionException;

/**
 * Sends HTTP requests to the MAXFI API.
 *
 * The default implementation is {@see CurlTransport}. Provide your own to route
 * requests through a framework HTTP client, a proxy, or a test double.
 *
 * Contract:
 *  - Return a {@see Response} for every HTTP response, whatever its status code
 *    (4xx and 5xx are not exceptions at this level).
 *  - Throw {@see ConnectionException} when no HTTP response was received
 *    (DNS failure, refused connection, TLS error, timeout). Set
 *    `$requestSent = false` only when you are certain the request never left
 *    the machine; the client relies on it to decide whether a retry is safe.
 *  - Always verify the server's TLS certificate.
 */
interface TransportInterface
{
    /**
     * @throws ConnectionException
     */
    public function send(Request $request): Response;
}
