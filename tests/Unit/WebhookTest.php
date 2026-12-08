<?php

declare(strict_types=1);

namespace Maxfi\Tests\Unit;

use Maxfi\Exception\InvalidArgumentException;
use Maxfi\Exception\SignatureVerificationException;
use Maxfi\Webhook;

final class WebhookTest extends \PHPUnit\Framework\TestCase
{
    /**
     * Signed with the gateway's own code path
     * (crypto.createHmac('sha256', secret).update(body).digest('hex')), so this
     * test proves PHP and the gateway agree byte for byte.
     */
    private const BODY = '{"id":"evt_test_1","type":"payment.succeeded","livemode":false,"created_at":"2026-11-13T10:00:00.000Z","data":{"payment_id":"cs_test_1","amount":1050,"currency":"AZN","status":"succeeded"}}';
    private const SECRET = 'whsec_test_secret';
    private const SIGNATURE = 'sha256=a6475e59e1df11ebef2593266c17a5661d747a336be69d2cad865ef2c8da6601';

    public function testValidEventIsDecoded(): void
    {
        $event = Webhook::constructEvent(self::BODY, self::SIGNATURE, self::SECRET);
        self::assertSame('evt_test_1', $event['id']);
        self::assertSame('payment.succeeded', $event['type']);
        self::assertSame(1050, $event['data']['amount']);
    }

    public function testComputeSignatureMatchesGateway(): void
    {
        self::assertSame(substr(self::SIGNATURE, 7), Webhook::computeSignature(self::BODY, self::SECRET));
    }

    public function testUppercaseHexAndSpacesAreAccepted(): void
    {
        $event = Webhook::constructEvent(self::BODY, '  SHA256=' . strtoupper(substr(self::SIGNATURE, 7)) . ' ', self::SECRET);
        self::assertSame('evt_test_1', $event['id']);
    }

    public function testWrongSecretIsRejected(): void
    {
        $this->expectException(SignatureVerificationException::class);
        Webhook::constructEvent(self::BODY, self::SIGNATURE, 'whsec_other');
    }

    public function testTamperedBodyIsRejected(): void
    {
        $this->expectException(SignatureVerificationException::class);
        Webhook::constructEvent(str_replace('1050', '1', self::BODY), self::SIGNATURE, self::SECRET);
    }

    public function testReencodedBodyIsRejected(): void
    {
        // Decoding and re-encoding changes the bytes; the raw body must be used.
        $reencoded = (string) json_encode(json_decode(self::BODY, true), JSON_PRETTY_PRINT);
        $this->expectException(SignatureVerificationException::class);
        Webhook::constructEvent($reencoded, self::SIGNATURE, self::SECRET);
    }

    public function testMissingHeader(): void
    {
        try {
            Webhook::constructEvent(self::BODY, null, self::SECRET);
            self::fail('expected exception');
        } catch (SignatureVerificationException $e) {
            self::assertSame('missing_signature', $e->getErrorCode());
        }
    }

    /**
     * @dataProvider malformedHeaders
     */
    public function testMalformedHeader(string $header): void
    {
        try {
            Webhook::constructEvent(self::BODY, $header, self::SECRET);
            self::fail('expected exception');
        } catch (SignatureVerificationException $e) {
            self::assertSame('malformed_signature', $e->getErrorCode());
        }
    }

    /**
     * @return iterable<array{string}>
     */
    public static function malformedHeaders(): iterable
    {
        yield ['a6475e59e1df11ebef2593266c17a5661d747a336be69d2cad865ef2c8da6601'];
        yield ['sha1=abc'];
        yield ['sha256=xyz'];
        yield ['t=123,v1=abc'];
    }

    public function testSecretRotationAcceptsAnyListedSecret(): void
    {
        $event = Webhook::constructEvent(self::BODY, self::SIGNATURE, ['whsec_new', self::SECRET]);
        self::assertSame('evt_test_1', $event['id']);
    }

    public function testSeveralSignaturesInHeader(): void
    {
        $header = 'sha256=' . str_repeat('0', 64) . ', ' . self::SIGNATURE;
        self::assertSame('evt_test_1', Webhook::constructEvent(self::BODY, $header, self::SECRET)['id']);
    }

    public function testValidSignatureButNotAnEvent(): void
    {
        $body = '{"hello":"world"}';
        $signature = 'sha256=' . Webhook::computeSignature($body, self::SECRET);
        try {
            Webhook::constructEvent($body, $signature, self::SECRET);
            self::fail('expected exception');
        } catch (SignatureVerificationException $e) {
            self::assertSame('invalid_payload', $e->getErrorCode());
        }
    }

    public function testValidSignatureButInvalidJson(): void
    {
        $body = 'not json';
        $this->expectException(SignatureVerificationException::class);
        Webhook::constructEvent($body, 'sha256=' . Webhook::computeSignature($body, self::SECRET), self::SECRET);
    }

    public function testEmptySecretIsAProgrammingError(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Webhook::constructEvent(self::BODY, self::SIGNATURE, '');
    }

    public function testEmptySecretListIsAProgrammingError(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Webhook::constructEvent(self::BODY, self::SIGNATURE, []);
    }

    public function testSignatureFromServer(): void
    {
        self::assertSame(self::SIGNATURE, Webhook::signatureFromServer(['HTTP_X_MAXFI_SIGNATURE' => self::SIGNATURE]));
        self::assertNull(Webhook::signatureFromServer([]));
    }

    public function testEventTypesListMatchesGateway(): void
    {
        self::assertSame([
            'payment.requires_action', 'payment.succeeded', 'payment.failed', 'payment.refunded', 'payment.expired',
            'payout.processing', 'payout.succeeded', 'payout.failed', 'payout.canceled', 'payout.expired', 'payout.reversed', 'payout.fee_adjusted',
            'subscription.activated', 'subscription.renewed', 'subscription.past_due', 'subscription.unpaid', 'subscription.canceled',
            'subscription.trial_will_end',
            'topup.funded', 'topup.succeeded', 'topup.failed', 'topup.reversed', 'topup.expired', 'topup.needs_review',
            'service_operation.succeeded', 'service_operation.failed', 'service_operation.canceled',
            'checkout.session.expired', 'refund.pending', 'refund.succeeded', 'refund.failed',
            'report.ready', 'report.failed',
        ], Webhook::EVENT_TYPES);
    }
}
