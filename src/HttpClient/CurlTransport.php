<?php

declare(strict_types=1);

namespace Maxfi\HttpClient;

use Maxfi\Exception\ConnectionException;

/**
 * Default transport built on ext-curl.
 *
 * TLS certificates are always verified. Redirects are never followed: the
 * MAXFI API does not redirect, and following one would re-send the API key to
 * another address.
 */
final class CurlTransport implements TransportInterface
{
    /**
     * cURL errors that happen before any byte of the request is sent.
     * Retrying after them can never duplicate an operation.
     */
    private const NOT_SENT_ERRORS = [
        5,  // CURLE_COULDNT_RESOLVE_PROXY
        6,  // CURLE_COULDNT_RESOLVE_HOST
        7,  // CURLE_COULDNT_CONNECT
        35, // CURLE_SSL_CONNECT_ERROR
        60, // CURLE_PEER_FAILED_VERIFICATION / SSL_CACERT
    ];

    /** @var array<int, mixed> */
    private $extraOptions;

    /**
     * @param array<int, mixed> $extraOptions Additional CURLOPT_* values, e.g. a proxy
     *                                        (CURLOPT_PROXY) or a CA bundle (CURLOPT_CAINFO).
     *                                        Options that would disable TLS verification
     *                                        or enable redirects are rejected.
     */
    public function __construct(array $extraOptions = [])
    {
        if (!\function_exists('curl_init')) {
            throw new \RuntimeException('The MAXFI PHP library needs the curl extension (ext-curl).');
        }
        foreach ([\CURLOPT_SSL_VERIFYPEER, \CURLOPT_SSL_VERIFYHOST, \CURLOPT_FOLLOWLOCATION] as $forbidden) {
            if (\array_key_exists($forbidden, $extraOptions)) {
                throw new \InvalidArgumentException(
                    'CurlTransport does not allow overriding TLS verification or redirect options.'
                );
            }
        }
        $this->extraOptions = $extraOptions;
    }

    public function send(Request $request): Response
    {
        $handle = curl_init();
        if ($handle === false) {
            throw new ConnectionException('Could not initialise cURL.', false);
        }

        $headerLines = [];
        foreach ($request->getHeaders() as $name => $value) {
            $headerLines[] = $name . ': ' . $value;
        }
        // Disable "Expect: 100-continue", it adds a round trip for no benefit.
        $headerLines[] = 'Expect:';

        /** @var array<string, string> $responseHeaders */
        $responseHeaders = [];

        $options = [
            \CURLOPT_URL => $request->getUrl(),
            \CURLOPT_CUSTOMREQUEST => $request->getMethod(),
            \CURLOPT_HTTPHEADER => $headerLines,
            \CURLOPT_RETURNTRANSFER => true,
            \CURLOPT_FOLLOWLOCATION => false,
            \CURLOPT_SSL_VERIFYPEER => true,
            \CURLOPT_SSL_VERIFYHOST => 2,
            \CURLOPT_TIMEOUT_MS => (int) round($request->getTimeout() * 1000),
            \CURLOPT_CONNECTTIMEOUT_MS => (int) round($request->getConnectTimeout() * 1000),
            \CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$responseHeaders): int {
                $length = \strlen($line);
                $trimmed = trim($line);
                if (stripos($trimmed, 'HTTP/') === 0) {
                    // A new status line (e.g. after "100 Continue"): start over.
                    $responseHeaders = [];

                    return $length;
                }
                $colon = strpos($trimmed, ':');
                if ($colon !== false) {
                    $responseHeaders[strtolower(trim(substr($trimmed, 0, $colon)))] = trim(substr($trimmed, $colon + 1));
                }

                return $length;
            },
        ];
        if (\defined('CURLOPT_PROTOCOLS')) {
            $options[\CURLOPT_PROTOCOLS] = \CURLPROTO_HTTPS | \CURLPROTO_HTTP;
        }
        if ($request->getBody() !== null) {
            $options[\CURLOPT_POSTFIELDS] = $request->getBody();
        }
        foreach ($this->extraOptions as $option => $value) {
            $options[$option] = $value;
        }

        curl_setopt_array($handle, $options);

        $body = curl_exec($handle);
        $errno = curl_errno($handle);
        $error = curl_error($handle);
        $status = (int) curl_getinfo($handle, \CURLINFO_RESPONSE_CODE);
        $connectTime = (float) curl_getinfo($handle, \CURLINFO_CONNECT_TIME);
        if (\PHP_VERSION_ID < 80000) {
            curl_close($handle);
        }

        if ($body === false || $errno !== 0) {
            $sent = !\in_array($errno, self::NOT_SENT_ERRORS, true);
            if ($errno === 28 && $connectTime <= 0.0) {
                // CURLE_OPERATION_TIMEDOUT during connect: nothing was sent.
                $sent = false;
            }
            throw new ConnectionException(
                sprintf('Could not reach the MAXFI API (cURL error %d: %s).', $errno, $error),
                $sent,
                $errno === 28
            );
        }

        return new Response($status, $responseHeaders, \is_string($body) ? $body : '');
    }
}
