<?php

declare(strict_types=1);

namespace Maxfi\Service;

/**
 * Account balance.
 *
 * When the balance cannot be read, MAXFI answers HTTP 503 "BALANCE_UNAVAILABLE"
 * ({@see \Maxfi\Exception\ServerException}) instead of returning zeros:
 * never treat that error as an empty balance.
 */
final class BalanceService extends AbstractService
{
    /**
     * GET /v1/balance
     *
     * @return array<string, mixed> merchant_id, balances (list of {currency, available, pending, reserve}),
     *                              updated_at.
     */
    public function retrieve(): array
    {
        return $this->client->request('GET', '/v1/balance');
    }

    /**
     * Succeeded and refunded payments as balance entries, newest first.
     *
     * GET /v1/balance/transactions
     *
     * @param array<string, mixed> $params limit (1–200, default 20), offset.
     *
     * @return array<string, mixed> data, total, limit, offset.
     */
    public function transactions(array $params = []): array
    {
        return $this->client->request('GET', '/v1/balance/transactions', null, self::listQuery($params, ['limit', 'offset']));
    }
}
