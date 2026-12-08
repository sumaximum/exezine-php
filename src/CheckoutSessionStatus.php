<?php

declare(strict_types=1);

namespace Maxfi;

/**
 * Interpreted status of a checkout session, returned by
 * {@see Service\CheckoutSessionService::checkStatus()}.
 *
 * Statuses: "open" (waiting for the buyer), "processing", "requires_3ds_method",
 * "requires_action" (3-D Secure in progress), "succeeded", "failed", "expired".
 * An unknown future status is treated as still pending, never as paid.
 */
final class CheckoutSessionStatus
{
    private const FINAL_STATUSES = ['succeeded', 'failed', 'expired'];

    /** @var array<string, mixed> */
    private $session;

    /**
     * @param array<string, mixed> $session Response of GET /v2/payments/checkout/{id}.
     */
    public function __construct(array $session)
    {
        $this->session = $session;
    }

    public function getId(): string
    {
        return self::stringOrEmpty($this->session['id'] ?? null);
    }

    public function getStatus(): string
    {
        return self::stringOrEmpty($this->session['status'] ?? null);
    }

    /** The buyer paid. Before fulfilling an order also check {@see matches()}. */
    public function isPaid(): bool
    {
        return $this->getStatus() === 'succeeded';
    }

    public function isFailed(): bool
    {
        return $this->getStatus() === 'failed';
    }

    public function isExpired(): bool
    {
        return $this->getStatus() === 'expired';
    }

    /** The session will not change any more (paid, failed or expired). */
    public function isFinal(): bool
    {
        return \in_array($this->getStatus(), self::FINAL_STATUSES, true);
    }

    /** Still waiting for the buyer or for the payment result. */
    public function isPending(): bool
    {
        return !$this->isFinal();
    }

    /**
     * The session is for exactly this amount (minor units) and currency.
     * Compare with your order before marking it paid.
     */
    public function matches(int $amount, string $currency): bool
    {
        $sessionAmount = $this->getAmount();

        return $sessionAmount !== null
            && $sessionAmount === $amount
            && strtoupper($this->getCurrency()) === strtoupper($currency);
    }

    public function getAmount(): ?int
    {
        $amount = $this->session['amount'] ?? null;
        if (\is_int($amount)) {
            return $amount;
        }
        if (\is_string($amount) && ctype_digit($amount)) {
            return (int) $amount;
        }

        return null;
    }

    public function getCurrency(): string
    {
        return self::stringOrEmpty($this->session['currency'] ?? null);
    }

    /** MAXFI payment id, once the payment was recorded. */
    public function getPaymentId(): ?string
    {
        $id = $this->session['payment_id'] ?? null;

        return \is_string($id) && $id !== '' ? $id : null;
    }

    /** Your order number (`order_id` passed when the session was created). */
    public function getOrderId(): ?string
    {
        $id = $this->session['order_number'] ?? null;

        return \is_string($id) && $id !== '' ? $id : null;
    }

    public function isLivemode(): bool
    {
        return ($this->session['livemode'] ?? false) === true;
    }

    /**
     * The full session object as returned by the API.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return $this->session;
    }

    /**
     * @param mixed $value
     */
    private static function stringOrEmpty($value): string
    {
        return \is_string($value) ? $value : '';
    }
}
