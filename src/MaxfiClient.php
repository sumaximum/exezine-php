<?php

declare(strict_types=1);

namespace Maxfi;

use Maxfi\Exception\ApiException;
use Maxfi\Exception\ConnectionException;
use Maxfi\Exception\IdempotencyException;
use Maxfi\Exception\InvalidArgumentException;
use Maxfi\Exception\RateLimitException;
use Maxfi\HttpClient\CurlTransport;
use Maxfi\HttpClient\Request;
use Maxfi\HttpClient\Response;
use Maxfi\HttpClient\TransportInterface;
use Maxfi\Service\BalanceService;
use Maxfi\Service\CheckoutSessionService;
use Maxfi\Service\PaymentService;
use Maxfi\Service\PayoutService;
use Maxfi\Service\WidgetSessionService;

/**
 * Client for the MAXFI payments API.
 *
 * ```php
 * $maxfi = new \Maxfi\MaxfiClient(getenv('MAXFI_SECRET_KEY'));
 * $session = $maxfi->checkoutSessions->create([
 *     'amount' => 1050,          // minor units: 10.50
 *     'currency' => 'AZN',
 *     'order_id' => 'order-1001',
 * ]);
 * header('Location: ' . $session['checkout_url']);
 * ```
 *
 * Use a secret key (sk_test_ / sk_live_) or a restricted key (rk_test_ / rk_live_)
 * on your server only. Publishable keys (pk_) belong in the browser and are rejected.
 *
 * @property-read CheckoutSessionService $checkoutSessions
 * @property-read PaymentService         $payments
 * @property-read WidgetSessionService   $widgetSessions
 * @property-read PayoutService          $payouts
 * @property-read BalanceService         $balance
 */
final class MaxfiClient
{
    public const VERSION = '0.1.0';

    public const DEFAULT_BASE_URL = 'https://maxfi-api.exezine.az';

    private const KEY_PREFIXES = ['sk_test_', 'sk_live_', 'rk_test_', 'rk_live_', 'snd_', 'prd_'];

    private const TEST_KEY_PREFIXES = ['sk_test_', 'rk_test_', 'snd_'];

    /** Statuses after which an idempotent POST may be repeated with the same key. */
    private const RETRYABLE_POST_STATUSES = [502, 503, 504];

    /** Statuses after which a GET may be repeated. */
    private const RETRYABLE_GET_STATUSES = [500, 502, 503, 504];

    /** @var string */
    private $apiKey;

    /** @var string */
    private $baseUrl;

    /** @var float */
    private $timeout;

    /** @var float */
    private $connectTimeout;

    /** @var int */
    private $maxRetries;

    /** @var float */
    private $retryBaseDelay;

    /** @var TransportInterface */
    private $transport;

    /** @var callable(float): void */
    private $sleeper;

    /** @var string|null */
    private $appInfo;

    /** @var ApiResponse|null */
    private $lastResponse;

    /** @var array<string, object> */
    private $services = [];

    /**
     * @param string               $apiKey  Secret (sk_*) or restricted (rk_*) API key.
     * @param array<string, mixed> $options Keys:
     *     - base_url (string): API base URL. Default: https://maxfi-api.exezine.az
     *     - timeout (float|int): Total timeout per attempt, seconds. Default: 60.
     *     - connect_timeout (float|int): Connection timeout, seconds. Default: 10.
     *     - max_retries (int): Extra attempts for requests that are safe to repeat. Default: 2.
     *     - retry_base_delay (float|int): First retry delay, seconds; doubles each time. Default: 0.5.
     *     - transport (TransportInterface): Custom HTTP transport. Default: {@see CurlTransport}.
     *     - sleep (callable): Replaces usleep() between retries (for tests).
     */
    public function __construct(string $apiKey, array $options = [])
    {
        $apiKey = trim($apiKey);
        if ($apiKey === '') {
            throw new InvalidArgumentException('MAXFI API key is empty. Pass your secret key (sk_test_… or sk_live_…).');
        }
        if (strpos($apiKey, 'pk_') === 0) {
            throw new InvalidArgumentException(
                'A publishable key (pk_…) cannot call the server API. Use your secret key (sk_…) on the server; '
                . 'the publishable key is only for maxfi.js in the browser.'
            );
        }
        if (!self::hasPrefix($apiKey, self::KEY_PREFIXES) || !preg_match('/^[\x21-\x7e]{1,255}$/', $apiKey)) {
            throw new InvalidArgumentException(
                'Unrecognised MAXFI API key format. Expected a key starting with sk_test_, sk_live_, rk_test_ or rk_live_.'
            );
        }
        $known = ['base_url', 'timeout', 'connect_timeout', 'max_retries', 'retry_base_delay', 'transport', 'sleep'];
        foreach (array_keys($options) as $name) {
            if (!\in_array($name, $known, true)) {
                throw new InvalidArgumentException(sprintf('Unknown MaxfiClient option "%s".', (string) $name));
            }
        }

        $this->apiKey = $apiKey;
        $this->baseUrl = self::normaliseBaseUrl($options['base_url'] ?? self::DEFAULT_BASE_URL);
        $this->timeout = self::positiveNumber($options['timeout'] ?? 60, 'timeout');
        $this->connectTimeout = self::positiveNumber($options['connect_timeout'] ?? 10, 'connect_timeout');

        $maxRetries = $options['max_retries'] ?? 2;
        if (!\is_int($maxRetries) || $maxRetries < 0 || $maxRetries > 10) {
            throw new InvalidArgumentException('Option "max_retries" must be an integer from 0 to 10.');
        }
        $this->maxRetries = $maxRetries;

        $delay = $options['retry_base_delay'] ?? 0.5;
        if ((!\is_int($delay) && !\is_float($delay)) || $delay < 0) {
            throw new InvalidArgumentException('Option "retry_base_delay" must be a non-negative number of seconds.');
        }
        $this->retryBaseDelay = (float) $delay;

        $transport = $options['transport'] ?? null;
        if ($transport !== null && !$transport instanceof TransportInterface) {
            throw new InvalidArgumentException('Option "transport" must implement ' . TransportInterface::class . '.');
        }
        $this->transport = $transport ?? new CurlTransport();

        $sleep = $options['sleep'] ?? null;
        if ($sleep !== null && !\is_callable($sleep)) {
            throw new InvalidArgumentException('Option "sleep" must be callable.');
        }
        $this->sleeper = $sleep ?? static function (float $seconds): void {
            usleep((int) round($seconds * 1000000));
        };
    }

    /**
     * Identify your plugin or application in the User-Agent, e.g.
     * `setAppInfo('maxfi-woocommerce', '1.0.0')`. MAXFI support uses it to find your requests.
     */
    public function setAppInfo(string $name, ?string $version = null, ?string $url = null): self
    {
        if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9._\-]{0,63}$/', $name)) {
            throw new InvalidArgumentException('App name: 1–64 characters, letters, digits, ".", "_" or "-".');
        }
        if ($version !== null && !preg_match('/^[A-Za-z0-9][A-Za-z0-9.+_\-]{0,31}$/', $version)) {
            throw new InvalidArgumentException('App version: 1–32 characters, letters, digits, ".", "+", "_" or "-".');
        }
        if ($url !== null && !preg_match('#^https?://[^\s()]{1,200}$#', $url)) {
            throw new InvalidArgumentException('App URL must be an http(s) address without spaces.');
        }
        $this->appInfo = $name . ($version !== null ? '/' . $version : '') . ($url !== null ? ' (' . $url . ')' : '');

        return $this;
    }

    public function getUserAgent(): string
    {
        $ua = sprintf('maxfi-php/%s PHP/%s', self::VERSION, \PHP_VERSION);

        return $this->appInfo !== null ? $ua . ' ' . $this->appInfo : $ua;
    }

    /** True for test keys (sk_test_, rk_test_): requests run in the MAXFI sandbox. */
    public function isTestMode(): bool
    {
        return self::hasPrefix($this->apiKey, self::TEST_KEY_PREFIXES);
    }

    public function getBaseUrl(): string
    {
        return $this->baseUrl;
    }

    /** Metadata of the last successful response (status, headers, retries). */
    public function getLastResponse(): ?ApiResponse
    {
        return $this->lastResponse;
    }

    /**
     * @return CheckoutSessionService|PaymentService|WidgetSessionService|PayoutService|BalanceService
     */
    public function __get(string $name)
    {
        $map = [
            'checkoutSessions' => CheckoutSessionService::class,
            'payments' => PaymentService::class,
            'widgetSessions' => WidgetSessionService::class,
            'payouts' => PayoutService::class,
            'balance' => BalanceService::class,
        ];
        if (!isset($map[$name])) {
            throw new \LogicException(sprintf('Undefined property %s::$%s.', self::class, $name));
        }
        if (!isset($this->services[$name])) {
            $class = $map[$name];
            $this->services[$name] = new $class($this);
        }
        /** @var CheckoutSessionService|PaymentService|WidgetSessionService|PayoutService|BalanceService $service */
        $service = $this->services[$name];

        return $service;
    }

    public function __isset(string $name): bool
    {
        return \in_array($name, ['checkoutSessions', 'payments', 'widgetSessions', 'payouts', 'balance'], true);
    }

    /**
     * Send a request and decode the JSON object it returns.
     *
     * Most code should use the resource services instead. This is public so
     * that plugins can call endpoints added to MAXFI after this library version.
     *
     * @param array<string, mixed>|null $body    JSON body for POST.
     * @param array<string, mixed>      $query   Query parameters; nulls are dropped.
     * @param array<string, mixed>      $options Keys:
     *     - idempotent (bool): The endpoint honours Idempotency-Key (POST only).
     *     - idempotency_key (string|null): Use this key instead of a generated one.
     *     - timeout (float|int): Override the timeout for this call.
     *
     * @return array<string, mixed>
     *
     * @throws ApiException
     * @throws ConnectionException
     */
    public function request(string $method, string $path, ?array $body = null, array $query = [], array $options = []): array
    {
        $method = strtoupper($method);
        if ($method !== 'GET' && $method !== 'POST') {
            throw new InvalidArgumentException('Only GET and POST are used by the MAXFI API.');
        }
        if ($path === '' || $path[0] !== '/') {
            throw new InvalidArgumentException('Path must start with "/".');
        }

        $url = $this->baseUrl . $path;
        $filtered = array_filter($query, static function ($v): bool {
            return $v !== null;
        });
        if ($filtered !== []) {
            $url .= '?' . http_build_query($filtered, '', '&', \PHP_QUERY_RFC3986);
        }

        $headers = [
            'X-API-Key' => $this->apiKey,
            'Accept' => 'application/json',
            'User-Agent' => $this->getUserAgent(),
        ];

        $payload = null;
        $idempotencyKey = null;
        if ($method === 'POST') {
            $headers['Content-Type'] = 'application/json';
            $payload = self::encodeJson($body ?? []);
            if (!empty($options['idempotent'])) {
                $idempotencyKey = isset($options['idempotency_key']) ? (string) $options['idempotency_key'] : self::generateIdempotencyKey();
                self::assertIdempotencyKey($idempotencyKey);
                $headers['Idempotency-Key'] = $idempotencyKey;
            } elseif (isset($options['idempotency_key'])) {
                throw new InvalidArgumentException('This MAXFI endpoint does not support Idempotency-Key.');
            }
        }

        $timeout = isset($options['timeout']) ? self::positiveNumber($options['timeout'], 'timeout') : $this->timeout;
        $request = new Request($method, $url, $headers, $payload, $timeout, min($this->connectTimeout, $timeout));
        $retrySafe = $method === 'GET' || $idempotencyKey !== null;

        $attempt = 0;
        while (true) {
            $attempt++;
            try {
                $response = $this->transport->send($request);
            } catch (ConnectionException $e) {
                // Nothing was sent: repeating is always safe. Something may have
                // been sent: repeat only when the same Idempotency-Key protects it.
                if ($attempt <= $this->maxRetries && ($retrySafe || !$e->wasRequestSent())) {
                    $this->sleepBeforeRetry($attempt, null);
                    continue;
                }
                throw $e;
            }

            $status = $response->getStatusCode();
            if ($status >= 200 && $status < 300) {
                $this->lastResponse = new ApiResponse($response, $attempt, $idempotencyKey);

                return self::decodeObject($response);
            }

            $error = ApiException::fromResponse($response);
            if ($attempt <= $this->maxRetries && $this->shouldRetry($method, $retrySafe, $error)) {
                $this->sleepBeforeRetry($attempt, $error instanceof RateLimitException ? $error->getRetryAfter() : null);
                continue;
            }
            throw $error;
        }
    }

    private function shouldRetry(string $method, bool $retrySafe, ApiException $error): bool
    {
        $status = (int) $error->getHttpStatus();
        if ($status === 429) {
            // Rejected before processing: repeating cannot duplicate anything.
            return true;
        }
        if (!$retrySafe) {
            return false;
        }
        if ($error instanceof IdempotencyException && $error->isInProgress()) {
            return true;
        }

        return \in_array($status, $method === 'GET' ? self::RETRYABLE_GET_STATUSES : self::RETRYABLE_POST_STATUSES, true);
    }

    private function sleepBeforeRetry(int $attempt, ?int $retryAfter): void
    {
        $delay = $this->retryBaseDelay * (2 ** ($attempt - 1));
        $delay = min($delay, 8.0);
        if ($delay > 0) {
            // Full jitter within [delay/2, delay] so parallel clients spread out.
            $delay = $delay / 2 + (mt_rand() / mt_getrandmax()) * ($delay / 2);
        }
        if ($retryAfter !== null) {
            $delay = max($delay, (float) min($retryAfter, 30));
        }
        if ($delay > 0) {
            ($this->sleeper)($delay);
        }
    }

    /**
     * A random Idempotency-Key (UUID v4).
     */
    public static function generateIdempotencyKey(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = \chr((\ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = \chr((\ord($bytes[8]) & 0x3f) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }

    private static function assertIdempotencyKey(string $key): void
    {
        if ($key === '' || \strlen($key) > 255 || preg_match('/[^\x21-\x7e]/', $key)) {
            throw new InvalidArgumentException('Idempotency-Key must be 1–255 printable ASCII characters without spaces.');
        }
    }

    /**
     * @param array<string, mixed> $body
     */
    private static function encodeJson(array $body): string
    {
        $data = $body === [] ? new \stdClass() : $body;
        $json = json_encode($data, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_PRESERVE_ZERO_FRACTION);
        if ($json === false) {
            throw new InvalidArgumentException('Request parameters could not be encoded as JSON: ' . json_last_error_msg());
        }

        return $json;
    }

    /**
     * @return array<string, mixed>
     */
    private static function decodeObject(Response $response): array
    {
        $body = $response->getBody();
        $decoded = json_decode($body, true);
        if (!\is_array($decoded) || ($decoded !== [] && array_keys($decoded) === range(0, \count($decoded) - 1))) {
            throw new ApiException(
                'MAXFI API returned a response that is not a JSON object.',
                'invalid_response',
                $response->getStatusCode(),
                $response->getHeader('x-request-id'),
                null,
                $body,
                $response->getHeaders()
            );
        }

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    /**
     * @param mixed $value
     */
    private static function normaliseBaseUrl($value): string
    {
        if (!\is_string($value) || !preg_match('~^https?://[^\s/?#]+(/[^\s?#]*)?$~', $value)) {
            throw new InvalidArgumentException('Option "base_url" must be an absolute http(s) URL without query or fragment.');
        }
        $url = rtrim($value, '/');
        if (strpos($url, 'http://') === 0 && !preg_match('#^http://(localhost|127\.0\.0\.1|\[::1\])(:\d+)?(/|$)#', $url)) {
            throw new InvalidArgumentException('Option "base_url" must use https (http is allowed only for localhost).');
        }

        return $url;
    }

    /**
     * @param mixed $value
     */
    private static function positiveNumber($value, string $name): float
    {
        if ((!\is_int($value) && !\is_float($value)) || $value <= 0) {
            throw new InvalidArgumentException(sprintf('Option "%s" must be a positive number of seconds.', $name));
        }

        return (float) $value;
    }

    /**
     * @param list<string> $prefixes
     */
    private static function hasPrefix(string $value, array $prefixes): bool
    {
        foreach ($prefixes as $prefix) {
            if (strpos($value, $prefix) === 0) {
                return true;
            }
        }

        return false;
    }
}
