<?php

declare(strict_types=1);

namespace Maxfi\Service;

/**
 * Payments: list, retrieve, capture, void, refund.
 *
 * A test key sees only test payments and a live key only live payments.
 */
final class PaymentService extends AbstractService
{
    /**
     * List payments, newest first.
     *
     * GET /v2/payments
     *
     * @param array<string, mixed> $params limit (1–100, default 20), offset, status, from, to (ISO 8601).
     *
     * @return array<string, mixed> data (list of payments), total, limit, offset.
     */
    public function all(array $params = []): array
    {
        return $this->client->request(
            'GET',
            '/v2/payments',
            null,
            self::listQuery($params, ['limit', 'offset', 'status', 'from', 'to'])
        );
    }

    /**
     * Retrieve a payment by its MAXFI id (pay_…, cs_…) or your order id.
     *
     * GET /v2/payments/{id}
     *
     * @return array<string, mixed> id, order_id, checkout_session_id, amount, currency, status, payment_method,
     *                              description, card_last4, card_brand, customer_email, error_code, error_message,
     *                              metadata, created_at, updated_at.
     */
    public function retrieve(string $id): array
    {
        return $this->client->request('GET', self::path('/v2/payments/%s', $id));
    }

    /**
     * Capture an authorised payment, fully or partly.
     *
     * POST /v2/payments/{id}/capture
     *
     * @param array<string, mixed> $params ['amount' => int], minor units; omit to capture the full amount.
     * @param array<string, mixed> $opts   ['idempotency_key' => string]
     *
     * @return array<string, mixed> id, status, amount_captured, currency.
     */
    public function capture(string $id, array $params = [], array $opts = []): array
    {
        self::assertAmount($params, false);

        return $this->client->request('POST', self::path('/v2/payments/%s/capture', $id), self::clean($params), [], self::idempotent($opts));
    }

    /**
     * Cancel an authorisation that has not been captured.
     *
     * POST /v2/payments/{id}/void
     *
     * @param array<string, mixed> $opts ['idempotency_key' => string]
     *
     * @return array<string, mixed> id, status ("cancelled").
     */
    public function void(string $id, array $opts = []): array
    {
        return $this->client->request('POST', self::path('/v2/payments/%s/void', $id), [], [], self::idempotent($opts));
    }

    /**
     * Refund a payment, fully or partly.
     *
     * POST /v2/payments/{id}/refund
     *
     * Pass the id of the refund in your system as the idempotency key, so that a
     * repeated call never refunds twice:
     * `$maxfi->payments->refund($paymentId, ['amount' => 500], ['idempotency_key' => 'refund-' . $refundId])`.
     *
     * When the outcome is not yet known the response has `status` "refund_pending"
     * (HTTP 202): do not repeat the refund, check the payment later.
     *
     * @param array<string, mixed> $params amount (minor units; omit for the full remaining amount), reason (≤500).
     * @param array<string, mixed> $opts   ['idempotency_key' => string]
     *
     * @return array<string, mixed> id, status ("refunded", "partially_refunded" or "refund_pending"),
     *                              amount_refunded, total_refunded, remaining, reason.
     */
    public function refund(string $id, array $params = [], array $opts = []): array
    {
        self::assertAmount($params, false);

        return $this->client->request('POST', self::path('/v2/payments/%s/refund', $id), self::clean($params), [], self::idempotent($opts));
    }
}
