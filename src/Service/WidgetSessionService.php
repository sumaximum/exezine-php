<?php

declare(strict_types=1);

namespace Maxfi\Service;

use Maxfi\Exception\ApiException;

/**
 * Sessions for the maxfi.js widget.
 *
 * Create the session on your server and hand only its `session_id` to the
 * browser, where `new Maxfi('pk_…').openCheckout({ sessionId })` opens it.
 */
final class WidgetSessionService extends AbstractService
{
    /**
     * POST /widget/v1/session
     *
     * This endpoint does not de-duplicate requests, so a failed call is not
     * retried automatically (except when the request certainly never left
     * your server). Creating a second session is harmless: an unpaid session expires.
     *
     * @param array<string, mixed> $params Keys:
     *     - amount (int): Required. Minor units (1050 = 10.50).
     *     - currency (string): Required. ISO 4217, must be enabled for the key's channel.
     *     - order_id (string): Your order number, at most 128 characters.
     *     - description (string): At most 500 characters.
     *     - success_url (string): Where the buyer returns after paying.
     *     - cancel_url (string): Where the buyer returns after cancelling.
     *     - language (string): "az", "ru" or "en". Omit to use the buyer's browser language.
     *     - initial_method (string): Payment method tab opened first.
     *     - metadata (array): Returned in webhooks.
     *
     * @return array<string, mixed> session_id (cs_w_…), checkout_url, initial_method, expires_at, amount,
     *                              currency, status ("pending"), livemode.
     */
    public function create(array $params): array
    {
        self::assertAmount($params, true);
        self::assertCurrency($params);

        $response = $this->client->request('POST', '/widget/v1/session', self::clean($params));
        $data = $response['data'] ?? null;
        if (!\is_array($data)) {
            $last = $this->client->getLastResponse();
            throw new ApiException(
                'MAXFI API returned a widget session response without "data".',
                'invalid_response',
                $last !== null ? $last->getStatusCode() : 200,
                $last !== null ? $last->getRequestId() : null
            );
        }

        /** @var array<string, mixed> $data */
        return $data;
    }
}
