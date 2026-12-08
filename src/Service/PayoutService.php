<?php

declare(strict_types=1);

namespace Maxfi\Service;

use Maxfi\Exception\InvalidArgumentException;

/**
 * Payouts to recipients.
 *
 * Method "card": MAXFI returns a `payout_url`; send it to the recipient, who
 * enters their card on the MAXFI page. Card numbers are never sent through the API.
 * Payouts must be enabled for your account; a live payout reserves the amount
 * from your available balance.
 */
final class PayoutService extends AbstractService
{
    /**
     * POST /v2/payouts
     *
     * @param array<string, mixed> $params Keys:
     *     - method (string): Required. "card".
     *     - amount (int): Required. Minor units.
     *     - currency (string): Required. ISO 4217.
     *     - reference (string): Your unique reference, 1–64 characters (letters, digits, "_", "-", ".", ":").
     *                              Repeating a reference with the same parameters returns the same payout.
     *     - description (string): At most 255 characters.
     *     - metadata (array): At most 20 keys.
     *     - expires_in (int): Lifetime of the recipient link in seconds, 900–604800.
     * @param array<string, mixed> $opts ['idempotency_key' => string]
     *
     * @return array<string, mixed> id (po_…), object, method, status, amount, currency, reference, payout_url,
     *                              expires_at, livemode, created_at, ...
     */
    public function create(array $params, array $opts = []): array
    {
        $method = $params['method'] ?? null;
        if (!\is_string($method) || $method === '') {
            throw new InvalidArgumentException('"method" is required, e.g. "card".');
        }
        self::assertAmount($params, true);
        self::assertCurrency($params);

        return $this->client->request('POST', '/v2/payouts', self::clean($params), [], self::idempotent($opts));
    }

    /**
     * GET /v2/payouts
     *
     * @param array<string, mixed> $params limit (1–100), offset, status
     *                                     (pending, processing, succeeded, failed, canceled, expired, reversed).
     *
     * @return array<string, mixed> object ("list"), data, has_more.
     */
    public function all(array $params = []): array
    {
        return $this->client->request('GET', '/v2/payouts', null, self::listQuery($params, ['limit', 'offset', 'status']));
    }

    /**
     * GET /v2/payouts/{id}
     *
     * @return array<string, mixed>
     */
    public function retrieve(string $id): array
    {
        return $this->client->request('GET', self::path('/v2/payouts/%s', $id));
    }

    /**
     * Cancel a payout while the recipient has not entered a card yet.
     *
     * POST /v2/payouts/{id}/cancel
     *
     * @param array<string, mixed> $opts ['idempotency_key' => string]
     *
     * @return array<string, mixed>
     */
    public function cancel(string $id, array $opts = []): array
    {
        return $this->client->request('POST', self::path('/v2/payouts/%s/cancel', $id), [], [], self::idempotent($opts));
    }
}
