<?php

declare(strict_types=1);

namespace Maxfi\Service;

use Maxfi\Exception\InvalidArgumentException;
use Maxfi\MaxfiClient;

/**
 * Shared helpers for resource services.
 *
 * @internal
 */
abstract class AbstractService
{
    /** @var MaxfiClient */
    protected $client;

    final public function __construct(MaxfiClient $client)
    {
        $this->client = $client;
    }

    /**
     * Build a path with URL-encoded identifiers.
     */
    protected static function path(string $format, string ...$ids): string
    {
        $encoded = [];
        foreach ($ids as $id) {
            $id = trim($id);
            if ($id === '' || \strlen($id) > 255) {
                throw new InvalidArgumentException('The object id must be a non-empty string of at most 255 characters.');
            }
            $encoded[] = rawurlencode($id);
        }

        return vsprintf($format, $encoded);
    }

    /**
     * Drop top-level nulls and empty optional objects so the API sees them as absent.
     *
     * @param array<string, mixed> $params
     *
     * @return array<string, mixed>
     */
    protected static function clean(array $params): array
    {
        foreach ($params as $key => $value) {
            if ($value === null || ($value === [] && \in_array($key, ['metadata', 'customer', 'settings'], true))) {
                unset($params[$key]);
            }
        }

        return $params;
    }

    /**
     * Amounts are integers in minor units (1050 = 10.50). A float or a string
     * is almost always the major-unit amount passed by mistake, so it is refused.
     *
     * @param array<string, mixed> $params
     */
    protected static function assertAmount(array $params, bool $required): void
    {
        if (!\array_key_exists('amount', $params) || $params['amount'] === null) {
            if ($required) {
                throw new InvalidArgumentException('"amount" is required: an integer in minor units (1050 = 10.50).');
            }

            return;
        }
        if (!\is_int($params['amount']) || $params['amount'] <= 0) {
            throw new InvalidArgumentException(
                '"amount" must be a positive integer in minor units (1050 = 10.50), not a decimal amount.'
            );
        }
    }

    /**
     * @param array<string, mixed> $params
     */
    protected static function assertCurrency(array $params): void
    {
        $currency = $params['currency'] ?? null;
        if (!\is_string($currency) || !preg_match('/^[A-Za-z]{3}$/', $currency)) {
            throw new InvalidArgumentException('"currency" is required: a three-letter ISO 4217 code such as "AZN".');
        }
    }

    /**
     * Idempotency options for a POST that the API de-duplicates.
     *
     * @param array<string, mixed> $opts
     *
     * @return array<string, mixed>
     */
    protected static function idempotent(array $opts): array
    {
        $opts['idempotent'] = true;

        return $opts;
    }

    /**
     * @param array<string, mixed> $params
     * @param list<string>         $allowed
     *
     * @return array<string, mixed>
     */
    protected static function listQuery(array $params, array $allowed): array
    {
        foreach (array_keys($params) as $key) {
            if (!\in_array($key, $allowed, true)) {
                throw new InvalidArgumentException(sprintf(
                    'Unknown list filter "%s". Supported: %s.',
                    (string) $key,
                    implode(', ', $allowed)
                ));
            }
        }

        return $params;
    }
}
