<?php

declare(strict_types=1);

namespace Maxfi\Tests\Unit;

use Maxfi\Exception\ApiException;
use Maxfi\Exception\AuthenticationException;
use Maxfi\Exception\ConflictException;
use Maxfi\Exception\ConnectionException;
use Maxfi\Exception\ExceptionInterface;
use Maxfi\Exception\IdempotencyException;
use Maxfi\Exception\InvalidRequestException;
use Maxfi\Exception\NotFoundException;
use Maxfi\Exception\PermissionException;
use Maxfi\Exception\RateLimitException;
use Maxfi\Exception\ServerException;

final class ErrorsAndRetriesTest extends TestCase
{
    /**
     * @dataProvider errorResponses
     *
     * @param array<string, mixed>|string $body
     * @param class-string<ApiException> $class
     */
    public function testErrorMapping(int $status, $body, string $class, string $code, ?string $requestId): void
    {
        $client = $this->client(['max_retries' => 0]);
        $this->transport->push($status, $body);
        try {
            $client->payments->retrieve('pay_1');
            self::fail('expected exception');
        } catch (ApiException $e) {
            self::assertInstanceOf($class, $e);
            self::assertInstanceOf(ExceptionInterface::class, $e);
            self::assertSame($code, $e->getErrorCode());
            self::assertSame($status, $e->getHttpStatus());
            self::assertSame($status, $e->getCode());
            self::assertSame($requestId, $e->getRequestId());
        }
    }

    /**
     * @return iterable<string, array{int, array<string, mixed>|string, class-string<ApiException>, string, ?string}>
     */
    public static function errorResponses(): iterable
    {
        $err = static function (string $code, string $message, ?string $rid = 'req_1'): array {
            return ['error' => array_filter(['code' => $code, 'message' => $message, 'request_id' => $rid])];
        };
        yield 'validation' => [400, $err('VALIDATION_ERROR', 'amount: Expected number'), InvalidRequestException::class, 'VALIDATION_ERROR', 'req_1'];
        yield 'retired' => [410, $err('GONE', 'Retired'), InvalidRequestException::class, 'GONE', 'req_1'];
        yield 'auth' => [401, $err('UNAUTHORIZED', 'Invalid API key'), AuthenticationException::class, 'UNAUTHORIZED', 'req_1'];
        yield 'permission' => [403, $err('FORBIDDEN', 'Missing permission'), PermissionException::class, 'FORBIDDEN', 'req_1'];
        yield 'not found no request id' => [404, $err('SESSION_NOT_FOUND', 'not found', null), NotFoundException::class, 'SESSION_NOT_FOUND', null];
        yield 'conflict' => [409, $err('payout_not_cancelable', 'no'), ConflictException::class, 'payout_not_cancelable', 'req_1'];
        yield 'key reused' => [409, $err('IDEMPOTENCY_KEY_REUSED', 'reused'), IdempotencyException::class, 'IDEMPOTENCY_KEY_REUSED', 'req_1'];
        yield 'payment required' => [402, $err('insufficient_balance', 'no money'), ApiException::class, 'insufficient_balance', 'req_1'];
        yield 'rate limit' => [429, ['statusCode' => 429, 'error' => 'Too Many Requests', 'message' => 'Rate limit exceeded'], RateLimitException::class, 'rate_limited', null];
        yield 'balance unavailable' => [503, $err('BALANCE_UNAVAILABLE', 'later'), ServerException::class, 'BALANCE_UNAVAILABLE', 'req_1'];
        yield 'legacy string error' => [401, ['success' => false, 'error' => 'Merchant not authenticated'], AuthenticationException::class, 'unauthorized', null];
        yield 'html from proxy' => [502, '<html>Bad gateway</html>', ServerException::class, 'server_error', null];
    }

    public function testErrorKeepsMessageAndBody(): void
    {
        $client = $this->client();
        $this->transport->push(400, ['error' => ['code' => 'CURRENCY_NOT_ALLOWED', 'message' => 'Currency EUR is not enabled', 'request_id' => 'r1']]);
        try {
            $client->checkoutSessions->create(['amount' => 1, 'currency' => 'EUR']);
            self::fail('expected exception');
        } catch (InvalidRequestException $e) {
            self::assertSame('Currency EUR is not enabled', $e->getMessage());
            self::assertSame(['code' => 'CURRENCY_NOT_ALLOWED', 'message' => 'Currency EUR is not enabled', 'request_id' => 'r1'], $e->getError());
            self::assertStringContainsString('CURRENCY_NOT_ALLOWED', $e->getResponseBody());
        }
        self::assertCount(1, $this->transport->requests, '4xx is never retried');
    }

    public function testRateLimitRetryAfter(): void
    {
        $client = $this->client(['max_retries' => 0]);
        $this->transport->push(429, ['error' => ['code' => 'RATE_LIMITED', 'message' => 'slow down']], ['Retry-After' => '7']);
        try {
            $client->balance->retrieve();
            self::fail('expected exception');
        } catch (RateLimitException $e) {
            self::assertSame(7, $e->getRetryAfter());
        }
    }

    public function testGetIsRetriedOn5xxThenSucceeds(): void
    {
        $client = $this->client();
        $this->transport->push(503, ['error' => ['code' => 'BALANCE_UNAVAILABLE', 'message' => 'later']])->push(200, ['balances' => []]);
        $client->balance->retrieve();
        self::assertCount(2, $this->transport->requests);
        self::assertCount(1, $this->sleeps);
        self::assertSame(2, $client->getLastResponse() ? $client->getLastResponse()->getAttempts() : 0);
    }

    public function testGetGivesUpAfterMaxRetries(): void
    {
        $client = $this->client(['max_retries' => 2]);
        $this->transport->push(500, '')->push(500, '')->push(500, '');
        $this->expectException(ServerException::class);
        try {
            $client->payments->all();
        } finally {
            self::assertCount(3, $this->transport->requests);
        }
    }

    public function testIdempotentPostRetriedOnGatewayErrorWithSameKey(): void
    {
        $client = $this->client();
        $this->transport->push(502, '<html></html>')->push(200, ['id' => 'cs_1', 'status' => 'open']);
        $client->checkoutSessions->create(['amount' => 100, 'currency' => 'AZN']);
        self::assertCount(2, $this->transport->requests);
        [$first, $second] = $this->transport->requests;
        self::assertSame($first->getHeader('Idempotency-Key'), $second->getHeader('Idempotency-Key'));
        self::assertSame($first->getBody(), $second->getBody());
    }

    public function testIdempotentPostIsNotRetriedOn500(): void
    {
        $client = $this->client();
        $this->transport->push(500, ['error' => ['code' => 'INTERNAL_ERROR', 'message' => 'boom']]);
        $this->expectException(ServerException::class);
        try {
            $client->payments->refund('pay_1', ['amount' => 100]);
        } finally {
            self::assertCount(1, $this->transport->requests);
        }
    }

    public function testIdempotentPostRetriedAfterNetworkErrorWithSameKey(): void
    {
        $client = $this->client();
        $this->transport->pushNetworkError(true, true)->push(200, ['id' => 'pay_1', 'status' => 'refunded']);
        $client->payments->refund('pay_1', [], ['idempotency_key' => 'refund-1']);
        self::assertCount(2, $this->transport->requests);
        self::assertSame('refund-1', $this->transport->requests[1]->getHeader('Idempotency-Key'));
    }

    public function testInProgressConflictIsRetried(): void
    {
        $client = $this->client();
        $this->transport
            ->push(409, ['error' => ['code' => 'IDEMPOTENCY_IN_PROGRESS', 'message' => 'processing']])
            ->push(200, ['id' => 'po_1', 'status' => 'pending']);
        $client->payouts->create(['method' => 'card', 'amount' => 1, 'currency' => 'AZN']);
        self::assertCount(2, $this->transport->requests);
    }

    public function testKeyReusedIsNotRetried(): void
    {
        $client = $this->client();
        $this->transport->push(409, ['error' => ['code' => 'IDEMPOTENCY_KEY_REUSED', 'message' => 'reused']]);
        try {
            $client->checkoutSessions->create(['amount' => 1, 'currency' => 'AZN'], ['idempotency_key' => 'k']);
            self::fail('expected exception');
        } catch (IdempotencyException $e) {
            self::assertTrue($e->isKeyReused());
            self::assertFalse($e->isInProgress());
        }
        self::assertCount(1, $this->transport->requests);
    }

    public function testNonIdempotentPostIsNotRetriedAfterSentNetworkError(): void
    {
        $client = $this->client();
        $this->transport->pushNetworkError(true);
        try {
            $client->widgetSessions->create(['amount' => 100, 'currency' => 'AZN']);
            self::fail('expected exception');
        } catch (ConnectionException $e) {
            self::assertTrue($e->wasRequestSent());
            self::assertSame('connection_error', $e->getErrorCode());
            self::assertNull($e->getHttpStatus());
        }
        self::assertCount(1, $this->transport->requests);
    }

    public function testNonIdempotentPostIsRetriedWhenNothingWasSent(): void
    {
        $client = $this->client();
        $this->transport->pushNetworkError(false)->push(200, ['success' => true, 'data' => ['session_id' => 'cs_w_1']]);
        $client->widgetSessions->create(['amount' => 100, 'currency' => 'AZN']);
        self::assertCount(2, $this->transport->requests);
    }

    public function testNonIdempotentPostIsNotRetriedOn503(): void
    {
        $client = $this->client();
        $this->transport->push(503, ['error' => ['code' => 'X', 'message' => 'y']]);
        $this->expectException(ServerException::class);
        try {
            $client->widgetSessions->create(['amount' => 100, 'currency' => 'AZN']);
        } finally {
            self::assertCount(1, $this->transport->requests);
        }
    }

    public function testRateLimitIsRetriedHonouringRetryAfter(): void
    {
        $client = $this->client();
        $this->transport->push(429, ['error' => ['code' => 'RATE_LIMITED', 'message' => 'slow']], ['Retry-After' => '3'])
            ->push(200, ['success' => true, 'data' => ['session_id' => 'cs_w_1']]);
        $client->widgetSessions->create(['amount' => 100, 'currency' => 'AZN']);
        self::assertCount(2, $this->transport->requests);
        self::assertGreaterThanOrEqual(3.0, $this->sleeps[0]);
    }

    public function testNoRetriesWhenDisabled(): void
    {
        $client = $this->client(['max_retries' => 0]);
        $this->transport->pushNetworkError(false);
        $this->expectException(ConnectionException::class);
        $client->balance->retrieve();
    }

    public function testBackoffGrowsAndIsCapped(): void
    {
        $client = $this->client(['max_retries' => 5, 'retry_base_delay' => 4]);
        for ($i = 0; $i < 5; $i++) {
            $this->transport->push(503, '');
        }
        $this->transport->push(200, ['ok' => true]);
        $client->balance->retrieve();
        self::assertCount(5, $this->sleeps);
        foreach ($this->sleeps as $seconds) {
            self::assertLessThanOrEqual(8.0, $seconds);
            self::assertGreaterThan(0.0, $seconds);
        }
        self::assertGreaterThanOrEqual(1.0, $this->sleeps[0]);
        self::assertLessThanOrEqual(4.0, $this->sleeps[0]);
    }
}
