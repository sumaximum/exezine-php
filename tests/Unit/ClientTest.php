<?php

declare(strict_types=1);

namespace Maxfi\Tests\Unit;

use Maxfi\Exception\InvalidArgumentException;
use Maxfi\MaxfiClient;

final class ClientTest extends TestCase
{
    public function testRejectsEmptyKey(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new MaxfiClient('  ');
    }

    public function testRejectsPublishableKey(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('publishable key');
        new MaxfiClient('pk_test_123');
    }

    public function testRejectsUnknownKeyFormat(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new MaxfiClient('secret_123');
    }

    public function testRejectsKeyWithControlCharacters(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new MaxfiClient("sk_test_abc\r\nX-Evil: 1");
    }

    /**
     * @dataProvider validKeys
     */
    public function testAcceptsAllServerKeyFormats(string $key, bool $test): void
    {
        $client = new MaxfiClient($key, ['transport' => new MockTransport()]);
        self::assertSame($test, $client->isTestMode());
    }

    /**
     * @return iterable<array{string, bool}>
     */
    public static function validKeys(): iterable
    {
        yield ['sk_test_1', true];
        yield ['rk_test_1', true];
        yield ['snd_1', true];
        yield ['sk_live_1', false];
        yield ['rk_live_1', false];
        yield ['prd_1', false];
    }

    public function testRejectsUnknownOption(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('base_ur');
        new MaxfiClient('sk_test_1', ['base_ur' => 'https://example.com']);
    }

    public function testRejectsPlainHttpBaseUrl(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new MaxfiClient('sk_test_1', ['base_url' => 'http://maxfi-api.exezine.az']);
    }

    public function testAllowsHttpForLocalhost(): void
    {
        $client = new MaxfiClient('sk_test_1', ['base_url' => 'http://localhost:3000/', 'transport' => new MockTransport()]);
        self::assertSame('http://localhost:3000', $client->getBaseUrl());
    }

    public function testRejectsInvalidRetries(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new MaxfiClient('sk_test_1', ['max_retries' => -1]);
    }

    public function testRejectsInvalidTimeout(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new MaxfiClient('sk_test_1', ['timeout' => 0]);
    }

    public function testDefaultBaseUrl(): void
    {
        $client = new MaxfiClient('sk_test_1', ['transport' => new MockTransport()]);
        self::assertSame('https://maxfi-api.exezine.az', $client->getBaseUrl());
    }

    public function testSendsAuthAndUserAgentHeaders(): void
    {
        $client = $this->client();
        $this->transport->push(200, ['balances' => []]);
        $client->balance->retrieve();

        $request = $this->transport->last();
        self::assertSame('GET', $request->getMethod());
        self::assertSame('https://maxfi-api.exezine.az/v1/balance', $request->getUrl());
        self::assertSame('sk_test_abc123', $request->getHeader('X-API-Key'));
        self::assertSame('application/json', $request->getHeader('Accept'));
        self::assertNull($request->getBody());
        self::assertNull($request->getHeader('Idempotency-Key'));
        self::assertSame('maxfi-php/' . MaxfiClient::VERSION . ' PHP/' . PHP_VERSION, $request->getHeader('User-Agent'));
    }

    public function testAppInfoIsAppendedToUserAgent(): void
    {
        $client = $this->client();
        $client->setAppInfo('maxfi-woocommerce', '1.0.0', 'https://example.com');
        self::assertStringEndsWith(' maxfi-woocommerce/1.0.0 (https://example.com)', $client->getUserAgent());
    }

    public function testAppInfoRejectsHeaderInjection(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->client()->setAppInfo("plugin\r\nX-Evil: 1");
    }

    public function testCustomBaseUrlIsJoinedWithoutDoubleSlash(): void
    {
        $client = $this->client(['base_url' => 'https://api.example.test/']);
        $this->transport->push(200, ['data' => []]);
        $client->payments->all();
        self::assertSame('https://api.example.test/v2/payments', $this->transport->last()->getUrl());
    }

    public function testPerRequestTimeoutAndDefaults(): void
    {
        $client = $this->client(['timeout' => 30, 'connect_timeout' => 5]);
        $this->transport->push(200, ['ok' => true]);
        $client->request('GET', '/v1/balance', null, [], ['timeout' => 2]);
        self::assertSame(2.0, $this->transport->last()->getTimeout());
        self::assertSame(2.0, $this->transport->last()->getConnectTimeout());
    }

    public function testLastResponseMetadata(): void
    {
        $client = $this->client();
        $this->transport->push(200, ['id' => 'cs_1', 'status' => 'open'], ['idempotent-replay' => 'true', 'X-Request-Id' => 'req_9']);
        $client->checkoutSessions->create(['amount' => 100, 'currency' => 'AZN'], ['idempotency_key' => 'order-1']);

        $last = $client->getLastResponse();
        self::assertNotNull($last);
        self::assertSame(200, $last->getStatusCode());
        self::assertTrue($last->isIdempotentReplay());
        self::assertSame('order-1', $last->getIdempotencyKey());
        self::assertSame('req_9', $last->getRequestId());
        self::assertSame(1, $last->getAttempts());
    }

    public function testUnknownServiceProperty(): void
    {
        $this->expectException(\LogicException::class);
        $client = $this->client();
        /** @phpstan-ignore-next-line */
        $client->customers;
    }

    public function testRequestRejectsUnsupportedMethod(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->client()->request('DELETE', '/v2/payments/1');
    }

    public function testIdempotencyKeyOnNonIdempotentEndpointIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->client()->request('POST', '/widget/v1/session', [], [], ['idempotency_key' => 'x']);
    }

    public function testGeneratedIdempotencyKeysAreUuidV4AndUnique(): void
    {
        $a = MaxfiClient::generateIdempotencyKey();
        $b = MaxfiClient::generateIdempotencyKey();
        self::assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $a);
        self::assertNotSame($a, $b);
    }

    public function testInvalidIdempotencyKeyIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->client()->checkoutSessions->create(['amount' => 1, 'currency' => 'AZN'], ['idempotency_key' => "has space"]);
    }

    public function testJsonArrayResponseIsRejected(): void
    {
        $client = $this->client();
        $this->transport->push(200, '[1,2]');
        try {
            $client->balance->retrieve();
            self::fail('expected exception');
        } catch (\Maxfi\Exception\ApiException $e) {
            self::assertSame('invalid_response', $e->getErrorCode());
        }
    }
}
