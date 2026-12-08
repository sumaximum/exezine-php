<?php

declare(strict_types=1);

namespace Maxfi\Tests\Unit;

use Maxfi\Exception\ApiException;
use Maxfi\Exception\InvalidArgumentException;

final class ResourcesTest extends TestCase
{
    public function testCheckoutCreateSendsJsonWithGeneratedIdempotencyKey(): void
    {
        $client = $this->client();
        $this->transport->push(200, [
            'id' => 'cs_abc', 'checkout_url' => 'https://maxfi-api.exezine.az/checkout/cs_abc',
            'expires_at' => '2026-11-13T11:00:00.000Z', 'amount' => 1050, 'currency' => 'AZN',
            'status' => 'open', 'livemode' => false,
        ]);

        $session = $client->checkoutSessions->create([
            'amount' => 1050,
            'currency' => 'AZN',
            'order_id' => 'order-1001',
            'language' => 'az',
            'description' => null,
            'customer' => ['email' => 'buyer@example.com'],
            'metadata' => ['order_id' => 1001, 'gift' => false, 'note' => 'ok'],
        ]);

        self::assertSame('cs_abc', $session['id']);
        $request = $this->transport->last();
        self::assertSame('POST', $request->getMethod());
        self::assertSame('https://maxfi-api.exezine.az/v2/payments/checkout', $request->getUrl());
        self::assertSame('application/json', $request->getHeader('Content-Type'));
        self::assertMatchesRegularExpression('/^[0-9a-f-]{36}$/', (string) $request->getHeader('Idempotency-Key'));

        $body = $this->transport->lastJson();
        self::assertSame(1050, $body['amount']);
        self::assertArrayNotHasKey('description', $body, 'null parameters are not sent');
        self::assertSame(['order_id' => '1001', 'gift' => 'false', 'note' => 'ok'], $body['metadata']);
        self::assertSame(['email' => 'buyer@example.com'], $body['customer']);
    }

    public function testCheckoutCreateUsesCallerIdempotencyKey(): void
    {
        $client = $this->client();
        $this->transport->push(200, ['id' => 'cs_1']);
        $client->checkoutSessions->create(['amount' => 1, 'currency' => 'USD'], ['idempotency_key' => 'order-7-attempt-2']);
        self::assertSame('order-7-attempt-2', $this->transport->last()->getHeader('Idempotency-Key'));
    }

    public function testCheckoutCreateDropsEmptyMetadataSoItIsNotSentAsJsonArray(): void
    {
        $client = $this->client();
        $this->transport->push(200, ['id' => 'cs_1']);
        $client->checkoutSessions->create(['amount' => 1, 'currency' => 'USD', 'metadata' => []]);
        self::assertSame('{"amount":1,"currency":"USD"}', $this->transport->last()->getBody());
    }

    public function testCheckoutCreateRefusesDecimalAmount(): void
    {
        $client = $this->client();
        try {
            $client->checkoutSessions->create(['amount' => 10.5, 'currency' => 'AZN']);
            self::fail('expected exception');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('minor units', $e->getMessage());
        }
        self::assertSame([], $this->transport->requests, 'nothing is sent');
    }

    public function testCheckoutCreateRequiresCurrency(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->client()->checkoutSessions->create(['amount' => 100]);
    }

    public function testCheckoutCreateRefusesNonScalarMetadata(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->client()->checkoutSessions->create(['amount' => 1, 'currency' => 'AZN', 'metadata' => ['x' => ['nested']]]);
    }

    public function testCheckoutRetrieve(): void
    {
        $client = $this->client();
        $this->transport->push(200, ['id' => 'cs_abc', 'status' => 'succeeded']);
        $session = $client->checkoutSessions->retrieve('cs_abc');
        self::assertSame('succeeded', $session['status']);
        self::assertSame('https://maxfi-api.exezine.az/v2/payments/checkout/cs_abc', $this->transport->last()->getUrl());
    }

    public function testCheckoutRetrieveRequiresSessionId(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->client()->checkoutSessions->retrieve('pay_123');
    }

    public function testIdsAreUrlEncoded(): void
    {
        $client = $this->client();
        $this->transport->push(200, ['id' => 'x']);
        $client->payments->retrieve('order 1/../2?x');
        self::assertSame('https://maxfi-api.exezine.az/v2/payments/order%201%2F..%2F2%3Fx', $this->transport->last()->getUrl());
    }

    public function testEmptyIdIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->client()->payouts->retrieve('');
    }

    public function testCheckStatusPaidAndMatching(): void
    {
        $client = $this->client();
        $this->transport->push(200, [
            'id' => 'cs_abc', 'status' => 'succeeded', 'amount' => 1050, 'currency' => 'AZN',
            'payment_id' => 'cs_abc', 'order_number' => 'order-1', 'livemode' => true,
        ]);
        $status = $client->checkoutSessions->checkStatus('cs_abc');
        self::assertTrue($status->isPaid());
        self::assertTrue($status->isFinal());
        self::assertFalse($status->isPending());
        self::assertTrue($status->matches(1050, 'azn'));
        self::assertFalse($status->matches(1051, 'AZN'));
        self::assertFalse($status->matches(1050, 'USD'));
        self::assertSame('cs_abc', $status->getPaymentId());
        self::assertSame('order-1', $status->getOrderId());
        self::assertTrue($status->isLivemode());
    }

    /**
     * @dataProvider sessionStatuses
     */
    public function testCheckStatusInterpretation(string $status, bool $paid, bool $final): void
    {
        $client = $this->client();
        $this->transport->push(200, ['id' => 'cs_1', 'status' => $status, 'amount' => 1, 'currency' => 'AZN']);
        $result = $client->checkoutSessions->checkStatus('cs_1');
        self::assertSame($paid, $result->isPaid());
        self::assertSame($final, $result->isFinal());
        self::assertSame(!$final, $result->isPending());
    }

    /**
     * @return iterable<array{string, bool, bool}>
     */
    public static function sessionStatuses(): iterable
    {
        yield ['open', false, false];
        yield ['processing', false, false];
        yield ['requires_action', false, false];
        yield ['requires_3ds_method', false, false];
        yield ['succeeded', true, true];
        yield ['failed', false, true];
        yield ['expired', false, true];
        yield ['some_future_status', false, false];
    }

    public function testPaymentsListQuery(): void
    {
        $client = $this->client();
        $this->transport->push(200, ['data' => [], 'total' => 0, 'limit' => 50, 'offset' => 0]);
        $client->payments->all(['limit' => 50, 'status' => 'succeeded', 'from' => '2026-11-01T00:00:00Z', 'to' => null]);
        self::assertSame(
            'https://maxfi-api.exezine.az/v2/payments?limit=50&status=succeeded&from=2026-11-01T00%3A00%3A00Z',
            $this->transport->last()->getUrl()
        );
    }

    public function testPaymentsListRejectsUnknownFilter(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->client()->payments->all(['customer' => 'x']);
    }

    public function testCaptureVoidRefund(): void
    {
        $client = $this->client();
        $this->transport
            ->push(200, ['id' => 'pay_1', 'status' => 'succeeded', 'amount_captured' => 500, 'currency' => 'AZN'])
            ->push(200, ['id' => 'pay_2', 'status' => 'cancelled'])
            ->push(200, ['id' => 'pay_3', 'status' => 'partially_refunded', 'amount_refunded' => 100]);

        $client->payments->capture('pay_1', ['amount' => 500]);
        self::assertSame('https://maxfi-api.exezine.az/v2/payments/pay_1/capture', $this->transport->last()->getUrl());
        self::assertSame('{"amount":500}', $this->transport->last()->getBody());
        self::assertNotNull($this->transport->last()->getHeader('Idempotency-Key'));

        $client->payments->void('pay_2');
        self::assertSame('https://maxfi-api.exezine.az/v2/payments/pay_2/void', $this->transport->last()->getUrl());
        self::assertSame('{}', $this->transport->last()->getBody(), 'empty body is a JSON object');

        $refund = $client->payments->refund('pay_3', ['amount' => 100, 'reason' => 'requested_by_customer'], ['idempotency_key' => 'refund-55']);
        self::assertSame('partially_refunded', $refund['status']);
        self::assertSame('refund-55', $this->transport->last()->getHeader('Idempotency-Key'));
        self::assertSame(['amount' => 100, 'reason' => 'requested_by_customer'], $this->transport->lastJson());
    }

    public function testRefundPendingIsReturnedNotThrown(): void
    {
        $client = $this->client();
        $this->transport->push(202, ['id' => 'pay_1', 'status' => 'refund_pending', 'amount_refunded' => 0, 'refund_pending_amount' => 100]);
        $refund = $client->payments->refund('pay_1');
        self::assertSame('refund_pending', $refund['status']);
        self::assertSame(202, $client->getLastResponse() ? $client->getLastResponse()->getStatusCode() : null);
    }

    public function testCaptureRefusesDecimalAmount(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->client()->payments->capture('pay_1', ['amount' => '5.00']);
    }

    public function testWidgetSessionUnwrapsDataAndSendsNoIdempotencyKey(): void
    {
        $client = $this->client();
        $this->transport->push(200, ['success' => true, 'data' => [
            'session_id' => 'cs_w_1', 'checkout_url' => 'https://maxfi-api.exezine.az/checkout/cs_w_1',
            'status' => 'pending', 'amount' => 900, 'currency' => 'AZN', 'livemode' => false,
        ]]);
        $session = $client->widgetSessions->create(['amount' => 900, 'currency' => 'AZN', 'order_id' => 'o-1']);
        self::assertSame('cs_w_1', $session['session_id']);
        self::assertSame('https://maxfi-api.exezine.az/widget/v1/session', $this->transport->last()->getUrl());
        self::assertNull($this->transport->last()->getHeader('Idempotency-Key'));
    }

    public function testWidgetSessionWithoutDataIsAnError(): void
    {
        $client = $this->client();
        $this->transport->push(200, ['success' => true]);
        $this->expectException(ApiException::class);
        $client->widgetSessions->create(['amount' => 900, 'currency' => 'AZN']);
    }

    public function testPayouts(): void
    {
        $client = $this->client();
        $this->transport
            ->push(201, ['id' => 'po_1', 'object' => 'payout', 'status' => 'pending', 'payout_url' => 'https://maxfi-api.exezine.az/payout/tok'])
            ->push(200, ['object' => 'list', 'data' => [], 'has_more' => false])
            ->push(200, ['id' => 'po_1', 'object' => 'payout'])
            ->push(200, ['id' => 'po_1', 'object' => 'payout', 'status' => 'canceled']);

        $payout = $client->payouts->create(['method' => 'card', 'amount' => 2000, 'currency' => 'AZN', 'reference' => 'withdrawal-9']);
        self::assertSame('po_1', $payout['id']);
        self::assertSame('https://maxfi-api.exezine.az/v2/payouts', $this->transport->last()->getUrl());
        self::assertNotNull($this->transport->last()->getHeader('Idempotency-Key'));
        self::assertSame(['method' => 'card', 'amount' => 2000, 'currency' => 'AZN', 'reference' => 'withdrawal-9'], $this->transport->lastJson());

        $client->payouts->all(['status' => 'pending', 'limit' => 10]);
        self::assertSame('https://maxfi-api.exezine.az/v2/payouts?status=pending&limit=10', $this->transport->last()->getUrl());

        $client->payouts->retrieve('po_1');
        self::assertSame('https://maxfi-api.exezine.az/v2/payouts/po_1', $this->transport->last()->getUrl());

        $client->payouts->cancel('po_1');
        self::assertSame('https://maxfi-api.exezine.az/v2/payouts/po_1/cancel', $this->transport->last()->getUrl());
        self::assertNotNull($this->transport->last()->getHeader('Idempotency-Key'));
    }

    public function testPayoutRequiresMethod(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->client()->payouts->create(['amount' => 1, 'currency' => 'AZN']);
    }

    public function testBalance(): void
    {
        $client = $this->client();
        $this->transport
            ->push(200, ['merchant_id' => 'm', 'balances' => [['currency' => 'AZN', 'available' => 100, 'pending' => 0, 'reserve' => 0]]])
            ->push(200, ['data' => [], 'total' => 0, 'limit' => 5, 'offset' => 0]);
        $balance = $client->balance->retrieve();
        self::assertIsArray($balance['balances']);
        $client->balance->transactions(['limit' => 5]);
        self::assertSame('https://maxfi-api.exezine.az/v1/balance/transactions?limit=5', $this->transport->last()->getUrl());
    }
}
