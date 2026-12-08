<?php

declare(strict_types=1);

namespace Maxfi\Service;

use Maxfi\CheckoutSessionStatus;
use Maxfi\Exception\InvalidArgumentException;

/**
 * Sessions of the MAXFI hosted payment page.
 *
 * The buyer enters card details on the MAXFI page, never on your site.
 * Confirm the outcome with a signed webhook or with {@see checkStatus()},
 * never by the buyer arriving at `success_url`.
 */
final class CheckoutSessionService extends AbstractService
{
    /**
     * Create a session and send the buyer to its `checkout_url`.
     *
     * POST /v2/payments/checkout
     *
     * @param array<string, mixed> $params Keys:
     *     - amount (int): Required. Minor units (1050 = 10.50).
     *     - currency (string): Required. ISO 4217, must be enabled for your channel.
     *     - order_id (string): Your order number, at most 128 characters.
     *     - description (string): Shown on the payment page, at most 500 characters.
     *     - language (string): "az", "ru" or "en". Omit to use the buyer's browser language.
     *     - success_url (string): Where the buyer returns after paying.
     *     - cancel_url (string): Where the buyer returns after cancelling.
     *     - webhook_url (string): Webhook address for this session only.
     *     - initial_method (string): Payment method tab opened first, e.g. "card".
     *     - customer (array): email, phone, ip, name, first_name, last_name, country, city, zip, address.
     *     - settings (array): ['payment_methods' => ['card', ...]], methods allowed on this session.
     *     - metadata (array): String key/value pairs returned in webhooks. Scalars are converted to strings.
     *     - channel_id (string): Channel id, public id (ch_…) or code. Defaults to the key's channel.
     * @param array<string, mixed> $opts ['idempotency_key' => string], e.g. order id + attempt number.
     *
     * @return array<string, mixed> id (cs_…), checkout_url, expires_at, amount, currency, status ("open"), livemode.
     */
    public function create(array $params, array $opts = []): array
    {
        self::assertAmount($params, true);
        self::assertCurrency($params);
        $params = self::clean($params);
        if (isset($params['metadata'])) {
            $params['metadata'] = self::stringMetadata($params['metadata']);
        }

        return $this->client->request('POST', '/v2/payments/checkout', $params, [], self::idempotent($opts));
    }

    /**
     * Retrieve a session by id (cs_…).
     *
     * GET /v2/payments/checkout/{id}
     *
     * @return array<string, mixed> id, amount, currency, description, order_number, status, checkout_url,
     *                              card_last4, card_brand, payment_id, provider_reference, error_message,
     *                              created_at, updated_at, livemode.
     */
    public function retrieve(string $id): array
    {
        self::assertSessionId($id);

        return $this->client->request('GET', self::path('/v2/payments/checkout/%s', $id));
    }

    /**
     * Retrieve a session and interpret its status, for reconciling orders
     * whose webhook did not arrive.
     *
     * ```php
     * $status = $maxfi->checkoutSessions->checkStatus($order->maxfi_session_id);
     * if ($status->isPaid() && $status->matches($order->total_minor, $order->currency)) {
     *     $order->markPaid($status->getPaymentId());
     * } elseif ($status->isFinal()) {
     *     $order->markFailed();
     * } // otherwise: still pending, check again later
     * ```
     */
    public function checkStatus(string $id): CheckoutSessionStatus
    {
        return new CheckoutSessionStatus($this->retrieve($id));
    }

    private static function assertSessionId(string $id): void
    {
        if (strpos(trim($id), 'cs_') !== 0) {
            throw new InvalidArgumentException('Checkout session ids start with "cs_".');
        }
    }

    /**
     * The API accepts string values only; integers, floats and booleans are
     * converted so that e.g. an integer order id does not fail validation.
     *
     * @param mixed $metadata
     *
     * @return array<string, string>
     */
    private static function stringMetadata($metadata): array
    {
        if (!\is_array($metadata)) {
            throw new InvalidArgumentException('"metadata" must be an array of string keys and values.');
        }
        $out = [];
        foreach ($metadata as $key => $value) {
            if (\is_bool($value)) {
                $value = $value ? 'true' : 'false';
            } elseif (\is_int($value) || \is_float($value)) {
                $value = (string) $value;
            }
            if (!\is_string($value)) {
                throw new InvalidArgumentException(sprintf('metadata["%s"] must be a string, number or boolean.', (string) $key));
            }
            $out[(string) $key] = $value;
        }

        return $out;
    }
}
