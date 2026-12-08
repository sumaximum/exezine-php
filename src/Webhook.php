<?php

declare(strict_types=1);

namespace Maxfi;

use Maxfi\Exception\InvalidArgumentException;
use Maxfi\Exception\SignatureVerificationException;

/**
 * Verifies webhooks sent by MAXFI.
 *
 * Every delivery carries `X-MAXFI-Signature: sha256=<hex>`, where hex is
 * HMAC-SHA256 of the RAW request body with your webhook secret.
 *
 * ```php
 * $payload = file_get_contents('php://input');           // raw body, before any JSON decoding
 * $header  = $_SERVER['HTTP_X_MAXFI_SIGNATURE'] ?? null;
 * try {
 *     $event = \Maxfi\Webhook::constructEvent($payload, $header, getenv('MAXFI_WEBHOOK_SECRET'));
 * } catch (\Maxfi\Exception\SignatureVerificationException $e) {
 *     http_response_code(400);
 *     exit;
 * }
 * // The same event may be delivered more than once: de-duplicate by $event['id'].
 * if ($event['type'] === 'payment.succeeded') { ... }
 * http_response_code(200);
 * ```
 *
 * Event types: payment.requires_action, payment.succeeded, payment.failed,
 * payment.refunded, payment.expired, payout.processing, payout.succeeded,
 * payout.failed, payout.canceled, payout.expired, payout.reversed, payout.fee_adjusted,
 * subscription.activated, subscription.renewed, subscription.past_due,
 * subscription.unpaid, subscription.canceled, subscription.trial_will_end,
 * topup.funded, topup.succeeded, topup.failed, topup.reversed, topup.expired,
 * topup.needs_review, service_operation.succeeded, service_operation.failed,
 * service_operation.canceled.
 */
final class Webhook
{
    public const SIGNATURE_HEADER = 'X-MAXFI-Signature';

    public const EVENT_TYPES = [
        'payment.requires_action',
        'payment.succeeded',
        'payment.failed',
        'payment.refunded',
        'payment.expired',
        'payout.processing',
        'payout.succeeded',
        'payout.failed',
        'payout.canceled',
        'payout.expired',
        'payout.reversed',
        'payout.fee_adjusted',
        'subscription.activated',
        'subscription.renewed',
        'subscription.past_due',
        'subscription.unpaid',
        'subscription.canceled',
        'subscription.trial_will_end',
        'topup.funded',
        'topup.succeeded',
        'topup.failed',
        'topup.reversed',
        'topup.expired',
        'topup.needs_review',
        'service_operation.succeeded',
        'service_operation.failed',
        'service_operation.canceled',
        'checkout.session.expired',
        'refund.pending',
        'refund.succeeded',
        'refund.failed',
        'report.ready',
        'report.failed',
    ];

    private const SCHEME = 'sha256=';

    private function __construct()
    {
    }

    /**
     * Verify the signature and decode the event.
     *
     * @param string               $payload         The raw request body, exactly as received.
     * @param string|null          $signatureHeader Value of the X-MAXFI-Signature header.
     * @param string|list<string>  $secret          Your webhook secret. Pass several during secret rotation.
     *
     * @return array<string, mixed> The event: id, type, livemode, created_at, data.
     *
     * @throws SignatureVerificationException
     */
    public static function constructEvent(string $payload, ?string $signatureHeader, $secret): array
    {
        self::verifySignature($payload, $signatureHeader, $secret);

        $event = json_decode($payload, true);
        if (!\is_array($event)) {
            throw new SignatureVerificationException('The webhook body is not valid JSON.', 'invalid_payload');
        }
        if (!isset($event['id'], $event['type']) || !\is_string($event['id']) || !\is_string($event['type'])
            || !\array_key_exists('data', $event) || !\is_array($event['data'])) {
            throw new SignatureVerificationException('The webhook body is not a MAXFI event.', 'invalid_payload');
        }

        /** @var array<string, mixed> $event */
        return $event;
    }

    /**
     * Verify the signature only. Throws when it does not match.
     *
     * @param string|list<string> $secret
     *
     * @throws SignatureVerificationException
     */
    public static function verifySignature(string $payload, ?string $signatureHeader, $secret): void
    {
        $secrets = self::secrets($secret);
        $signatures = self::parseHeader($signatureHeader);

        foreach ($secrets as $candidateSecret) {
            $expected = self::computeSignature($payload, $candidateSecret);
            foreach ($signatures as $signature) {
                if (hash_equals($expected, $signature)) {
                    return;
                }
            }
        }

        throw new SignatureVerificationException(
            'The webhook signature does not match. Check the webhook secret and pass the raw request body.'
        );
    }

    /**
     * The hex HMAC-SHA256 of the body. The header value is "sha256=" followed by it.
     */
    public static function computeSignature(string $payload, string $secret): string
    {
        return hash_hmac('sha256', $payload, $secret);
    }

    /**
     * Read the signature header from $_SERVER-style arrays (HTTP_X_MAXFI_SIGNATURE).
     *
     * @param array<string, mixed> $server
     */
    public static function signatureFromServer(array $server): ?string
    {
        $value = $server['HTTP_X_MAXFI_SIGNATURE'] ?? null;

        return \is_string($value) ? $value : null;
    }

    /**
     * @return list<string> Lower-case hex signatures.
     */
    private static function parseHeader(?string $header): array
    {
        if ($header === null || trim($header) === '') {
            throw new SignatureVerificationException(
                'The X-MAXFI-Signature header is missing. Is a webhook secret configured for this endpoint?',
                'missing_signature'
            );
        }
        $signatures = [];
        foreach (explode(',', $header) as $part) {
            $part = trim($part);
            if (stripos($part, self::SCHEME) !== 0) {
                continue;
            }
            $hex = strtolower(substr($part, \strlen(self::SCHEME)));
            if (preg_match('/^[0-9a-f]{64}$/', $hex)) {
                $signatures[] = $hex;
            }
        }
        if ($signatures === []) {
            throw new SignatureVerificationException(
                'The X-MAXFI-Signature header is malformed; expected "sha256=<64 hex characters>".',
                'malformed_signature'
            );
        }

        return $signatures;
    }

    /**
     * @param mixed $secret
     *
     * @return list<string>
     */
    private static function secrets($secret): array
    {
        $list = \is_array($secret) ? array_values($secret) : [$secret];
        $out = [];
        foreach ($list as $item) {
            if (!\is_string($item) || $item === '') {
                throw new InvalidArgumentException('The webhook secret must be a non-empty string.');
            }
            $out[] = $item;
        }
        if ($out === []) {
            throw new InvalidArgumentException('At least one webhook secret is required.');
        }

        return $out;
    }
}
