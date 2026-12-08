# MAXFI PHP library

Official PHP client for the [MAXFI](https://dev.exezine.az) payments API: hosted payment page,
widget sessions, payments, refunds, payouts, balance and signed webhooks.

- PHP 7.4 – 8.4, no dependencies besides `ext-curl` and `ext-json`
- Card details never touch your server: buyers pay on the MAXFI payment page or in the maxfi.js widget
- Automatic `Idempotency-Key` on every request that changes money, and safe retries
- Typed exceptions with an error code and the MAXFI request id
- Constant-time webhook signature verification

## Installation

```bash
composer require exezine/exezine-php
```

## Keys

| Key | Where | Mode |
|---|---|---|
| `sk_test_…` / `sk_live_…` | your server only | test (sandbox) / live |
| `rk_test_…` / `rk_live_…` | your server only, restricted to a channel and permissions | test / live |
| `pk_test_…` / `pk_live_…` | the browser (maxfi.js) | not used |

The client refuses publishable keys: a `pk_` key cannot call the server API. A test key works
only with test objects and never moves money; a live key works only once your account is live.

```php
$maxfi = new \Maxfi\MaxfiClient(getenv('MAXFI_SECRET_KEY'), [
    // all optional:
    'timeout' => 60,          // seconds per attempt
    'connect_timeout' => 10,
    'max_retries' => 2,       // extra attempts for requests that are safe to repeat
]);

// Plugins and platforms: identify yourself in the User-Agent.
$maxfi->setAppInfo('maxfi-woocommerce', '1.0.0');
```

Amounts are **integers in minor units**: `1050` is 10.50 AZN. Passing `10.5` throws
`Maxfi\Exception\InvalidArgumentException` before anything is sent.

## Accept a payment on the MAXFI payment page

```php
$session = $maxfi->checkoutSessions->create([
    'amount' => 1050,
    'currency' => 'AZN',
    'order_id' => 'order-1001',
    'description' => 'Order #1001',
    'language' => 'az',                                  // optional; default: the buyer's browser language
    'success_url' => 'https://shop.example/thanks?order=1001',
    'cancel_url' => 'https://shop.example/cart',
    'customer' => ['email' => 'buyer@example.com'],
    'metadata' => ['order_id' => '1001'],
], [
    'idempotency_key' => 'order-1001-attempt-1',         // repeat-safe: the same key returns the same session
]);

// Store $session['id'] (cs_…) with the order, then:
header('Location: ' . $session['checkout_url']);
```

**Do not mark the order paid when the buyer lands on `success_url`**, anyone can open that URL.
Confirm the payment with a webhook (below) or with `checkStatus()`.

### Reconcile an order whose webhook did not arrive

```php
$status = $maxfi->checkoutSessions->checkStatus($order->maxfiSessionId);

if ($status->isPaid() && $status->matches($order->totalMinor, $order->currency)) {
    $order->markPaid($status->getPaymentId());
} elseif ($status->isFinal()) {               // failed or expired
    $order->markFailed();
}                                             // otherwise still pending: check again later
```

## Widget (maxfi.js)

Create the session on your server; give the browser only the session id and your publishable key.

```php
// POST /create-widget-session on your server
$session = $maxfi->widgetSessions->create([
    'amount' => 1050,
    'currency' => 'AZN',
    'order_id' => 'order-1001',
]);
echo json_encode(['sessionId' => $session['session_id']]);
```

```html
<script src="https://maxfi-api.exezine.az/widget/v1/maxfi.js"></script>
<script>
  const maxfi = new Maxfi('pk_test_…');
  maxfi.openCheckout({
    fetchSession: () => fetch('/create-widget-session', { method: 'POST' })
      .then(r => r.json()).then(d => d.sessionId),
    onSuccess: () => { /* show "thank you"; the webhook confirms the payment */ },
    onError: (e) => console.error(e),
  });
</script>
```

## Payments and refunds

```php
$list    = $maxfi->payments->all(['limit' => 20, 'status' => 'succeeded']);
$payment = $maxfi->payments->retrieve('cs_…');   // a MAXFI payment id or your order id

// Refund 5.00 of it. Use the id of the refund in your system as the idempotency key,
// so a repeated call can never refund twice.
$refund = $maxfi->payments->refund($payment['id'], [
    'amount' => 500,                // omit for the full remaining amount
    'reason' => 'requested_by_customer',
], ['idempotency_key' => 'refund-' . $refundId]);

if ($refund['status'] === 'refund_pending') {
    // The outcome is being verified with the processor. Do NOT repeat the refund;
    // check the payment later or wait for the payment.refunded webhook.
}

// Payments authorised with manual capture:
$maxfi->payments->capture($paymentId, ['amount' => 800]);   // partial or full
$maxfi->payments->void($paymentId);
```

## Webhooks

MAXFI signs every delivery: `X-MAXFI-Signature: sha256=<HMAC-SHA256(secret, raw body)>`.

```php
$payload = file_get_contents('php://input');                  // the RAW body, before json_decode
$header  = \Maxfi\Webhook::signatureFromServer($_SERVER);     // HTTP_X_MAXFI_SIGNATURE

try {
    $event = \Maxfi\Webhook::constructEvent($payload, $header, getenv('MAXFI_WEBHOOK_SECRET'));
} catch (\Maxfi\Exception\SignatureVerificationException $e) {
    http_response_code(400);
    exit;
}

// The same event can be delivered more than once: de-duplicate by $event['id'].
switch ($event['type']) {
    case 'payment.succeeded':
        $data = $event['data'];   // payment_id, session_id, order_number, amount, currency, status, ...
        // Check amount and currency against your order before fulfilling it.
        break;
    case 'payment.failed':
    case 'payment.expired':
    case 'payment.refunded':
        break;
}
http_response_code(200);
```

Event types: `payment.requires_action`, `payment.succeeded`, `payment.failed`,
`payment.refunded`, `payment.expired`, `payout.processing`, `payout.succeeded`,
`payout.failed`, `payout.canceled`, `payout.expired`, `payout.reversed`, `payout.fee_adjusted`, `subscription.activated`, `subscription.renewed`, `subscription.past_due`, `subscription.unpaid`, `subscription.canceled`, `subscription.trial_will_end`, `topup.funded`, `topup.succeeded`, `topup.failed`, `topup.reversed`, `topup.expired`, `topup.needs_review`
(also available as `\Maxfi\Webhook::EVENT_TYPES`).

During secret rotation pass both secrets: `constructEvent($payload, $header, [$new, $old])`.

## Payouts

Payout method `card`: MAXFI returns a `payout_url` for the recipient, who enters their card on the
MAXFI page. Payouts must be enabled for your account.

```php
$payout = $maxfi->payouts->create([
    'method' => 'card',
    'amount' => 2000,
    'currency' => 'AZN',
    'reference' => 'withdrawal-9',     // your unique reference
]);
// send $payout['payout_url'] to the recipient

$maxfi->payouts->retrieve($payout['id']);
$maxfi->payouts->all(['status' => 'pending']);
$maxfi->payouts->cancel($payout['id']);   // while the recipient has not entered a card
```

## Balance

```php
$balance = $maxfi->balance->retrieve();       // ['balances' => [['currency', 'available', 'pending', 'reserve'], ...]]
$entries = $maxfi->balance->transactions(['limit' => 50]);
```

If the balance cannot be read, MAXFI answers `503 BALANCE_UNAVAILABLE` (a `ServerException`)
instead of zeros, never treat that error as an empty balance.

## Errors

Every exception implements `Maxfi\Exception\ExceptionInterface`.

| Exception | When |
|---|---|
| `InvalidArgumentException` | invalid argument, raised before any request |
| `InvalidRequestException` | HTTP 400 / 410 / 422: fix the request |
| `AuthenticationException` | HTTP 401: invalid key, or live key on an account that is not live |
| `PermissionException` | HTTP 403: restricted key without the permission |
| `NotFoundException` | HTTP 404: not found, another account's object, or the other mode |
| `ConflictException` / `IdempotencyException` | HTTP 409 |
| `RateLimitException` | HTTP 429 (`getRetryAfter()`) |
| `ServerException` | HTTP 5xx |
| `ApiException` | any other error status (e.g. 402 `insufficient_balance`), or an unreadable response |
| `ConnectionException` | no response: DNS, connection, TLS or timeout (`wasRequestSent()`) |
| `SignatureVerificationException` | webhook verification failed |

```php
try {
    $maxfi->checkoutSessions->create([...]);
} catch (\Maxfi\Exception\ApiException $e) {
    $e->getErrorCode();   // e.g. "CURRENCY_NOT_ALLOWED"
    $e->getHttpStatus();  // e.g. 400
    $e->getRequestId();   // quote it to MAXFI support
    $e->getMessage();
} catch (\Maxfi\Exception\ConnectionException $e) {
    // The request may or may not have reached MAXFI ($e->wasRequestSent()).
    // Repeat with the SAME idempotency key, or check with a GET.
}
```

## Retries and idempotency

- Requests that change money (`checkoutSessions->create`, `payments->capture|void|refund`,
  `payouts->create|cancel`) always carry an `Idempotency-Key`, generated, or the one you pass.
  MAXFI performs the operation once per key; a repeat returns the stored response. Reusing a key
  for a different request raises `IdempotencyException` (`IDEMPOTENCY_KEY_REUSED`).
- Retried automatically (with the same key, exponential backoff with jitter): connection errors
  and timeouts, HTTP 502/503/504, `IDEMPOTENCY_IN_PROGRESS` and 429; GET requests also on 500.
  A request that certainly never left your server is retried even without a key.
- Not retried: `widgetSessions->create` after the request was sent (the endpoint does not
  de-duplicate; an unpaid session simply expires), and every 4xx.
- `$maxfi->getLastResponse()` exposes the status, headers, attempts and whether MAXFI replayed
  a stored response (`isIdempotentReplay()`).

## Custom HTTP transport

Implement `Maxfi\HttpClient\TransportInterface` to route requests through your framework's HTTP
client or a proxy; pass it as `['transport' => $transport]`. The default `CurlTransport` always
verifies TLS certificates and never follows redirects; extra cURL options (e.g. `CURLOPT_PROXY`,
`CURLOPT_CAINFO`) can be passed to its constructor.

## Calling newer endpoints

`$maxfi->request('GET'|'POST', '/path', $body, $query, $options)` sends an authenticated request
and returns the decoded JSON object, with the same error handling and retries.

## Testing your integration

Use a test key (`sk_test_…`) and the sandbox test cards, e.g. `4242 4242 4242 4242` (success),
`4000 0000 0000 0002` (declined), `4000 0000 0000 3220` (3-D Secure). The full list is in the
MAXFI merchant cabinet (Developers → Sandbox) and on [dev.exezine.az](https://dev.exezine.az).

## Development

```bash
composer install
composer test        # unit tests with a mocked transport
composer analyse     # PHPStan level 8
MAXFI_TEST_KEY=sk_test_… composer test:e2e   # optional, against the sandbox
```

## License

MIT: see [LICENSE](LICENSE).
