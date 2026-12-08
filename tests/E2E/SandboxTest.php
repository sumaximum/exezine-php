<?php

declare(strict_types=1);

namespace Maxfi\Tests\E2E;

use Maxfi\Exception\AuthenticationException;
use Maxfi\Exception\NotFoundException;
use Maxfi\Exception\ServerException;
use Maxfi\MaxfiClient;

/**
 * End-to-end test against the MAXFI sandbox. Runs only when MAXFI_TEST_KEY
 * holds a test key (sk_test_…). Nothing here moves real money.
 *
 * Optional: MAXFI_BASE_URL (default https://maxfi-api.exezine.az),
 *           MAXFI_TEST_CURRENCY (a currency enabled for the key's channel, default AZN).
 */
final class SandboxTest extends \PHPUnit\Framework\TestCase
{
    /** @var MaxfiClient */
    private $client;

    /** @var string */
    private $currency;

    protected function setUp(): void
    {
        $key = getenv('MAXFI_TEST_KEY');
        if (!\is_string($key) || $key === '') {
            self::markTestSkipped('MAXFI_TEST_KEY is not set.');
        }
        if (strpos($key, 'sk_test_') !== 0 && strpos($key, 'rk_test_') !== 0) {
            self::fail('MAXFI_TEST_KEY must be a TEST key (sk_test_… or rk_test_…). Never run this suite with a live key.');
        }
        $options = [];
        $base = getenv('MAXFI_BASE_URL');
        if (\is_string($base) && $base !== '') {
            $options['base_url'] = $base;
        }
        $currency = getenv('MAXFI_TEST_CURRENCY');
        $this->currency = \is_string($currency) && $currency !== '' ? $currency : 'AZN';
        $this->client = new MaxfiClient($key, $options);
        $this->client->setAppInfo('maxfi-php-e2e', MaxfiClient::VERSION);
    }

    public function testCheckoutSessionLifecycle(): void
    {
        $orderId = 'php-e2e-' . bin2hex(random_bytes(6));
        $idempotencyKey = $orderId . '-1';
        $session = $this->client->checkoutSessions->create([
            'amount' => 1050,
            'currency' => $this->currency,
            'order_id' => $orderId,
            'description' => 'maxfi-php end-to-end test',
            'language' => 'en',
            'success_url' => 'https://example.com/success',
            'cancel_url' => 'https://example.com/cancel',
            'metadata' => ['source' => 'maxfi-php-e2e'],
        ], ['idempotency_key' => $idempotencyKey]);

        self::assertStringStartsWith('cs_', (string) $session['id']);
        self::assertStringContainsString('/checkout/', (string) $session['checkout_url']);
        self::assertSame('open', $session['status']);
        self::assertFalse($session['livemode']);

        // Same key, same request: MAXFI replays the stored response.
        $again = $this->client->checkoutSessions->create([
            'amount' => 1050,
            'currency' => $this->currency,
            'order_id' => $orderId,
            'description' => 'maxfi-php end-to-end test',
            'language' => 'en',
            'success_url' => 'https://example.com/success',
            'cancel_url' => 'https://example.com/cancel',
            'metadata' => ['source' => 'maxfi-php-e2e'],
        ], ['idempotency_key' => $idempotencyKey]);
        self::assertSame($session['id'], $again['id']);

        $status = $this->client->checkoutSessions->checkStatus((string) $session['id']);
        self::assertTrue($status->isPending());
        self::assertFalse($status->isPaid());
        self::assertTrue($status->matches(1050, $this->currency));
        self::assertSame($orderId, $status->getOrderId());
    }

    public function testWidgetSession(): void
    {
        $session = $this->client->widgetSessions->create([
            'amount' => 500,
            'currency' => $this->currency,
            'order_id' => 'php-e2e-w-' . bin2hex(random_bytes(4)),
        ]);
        self::assertStringStartsWith('cs_', (string) $session['session_id']);
        self::assertFalse($session['livemode']);
    }

    public function testPaymentsList(): void
    {
        $list = $this->client->payments->all(['limit' => 5]);
        self::assertIsArray($list['data']);
        self::assertLessThanOrEqual(5, \count($list['data']));
    }

    public function testUnknownSessionIsNotFound(): void
    {
        $this->expectException(NotFoundException::class);
        $this->client->checkoutSessions->retrieve('cs_does_not_exist_' . bin2hex(random_bytes(4)));
    }

    public function testBalanceIsReadableOrHonestlyUnavailable(): void
    {
        try {
            $balance = $this->client->balance->retrieve();
            self::assertIsArray($balance['balances']);
        } catch (ServerException $e) {
            self::assertSame('BALANCE_UNAVAILABLE', $e->getErrorCode());
        }
    }

    public function testInvalidKeyIsRejected(): void
    {
        $base = getenv('MAXFI_BASE_URL');
        $client = new MaxfiClient('sk_test_invalid_' . bin2hex(random_bytes(8)), \is_string($base) && $base !== '' ? ['base_url' => $base] : []);
        $this->expectException(AuthenticationException::class);
        $client->payments->all(['limit' => 1]);
    }
}
