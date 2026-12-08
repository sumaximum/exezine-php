# Changelog

## 0.1.0, 2026-11-13

First release.

- `MaxfiClient` with `checkoutSessions`, `payments`, `widgetSessions`, `payouts`, `balance`.
- Automatic `Idempotency-Key` on money-changing requests; retries for connection errors,
  502/503/504, 429 and `IDEMPOTENCY_IN_PROGRESS` (GET also on 500).
- `CheckoutSessionService::checkStatus()` for reconciling orders without a webhook.
- `Webhook::constructEvent()` with constant-time `sha256=` signature verification and secret rotation.
- Typed exceptions with error code, HTTP status and request id.
- Replaceable HTTP transport (`TransportInterface`), default `CurlTransport`.
