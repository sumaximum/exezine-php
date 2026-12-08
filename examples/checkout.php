<?php

/**
 * Create a MAXFI payment page session and redirect the buyer to it.
 *
 *   MAXFI_SECRET_KEY=sk_test_… php -S localhost:8000 examples/checkout.php
 */

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

$maxfi = new \Maxfi\MaxfiClient((string) getenv('MAXFI_SECRET_KEY'));

$orderId = 'demo-' . bin2hex(random_bytes(4));

try {
    $session = $maxfi->checkoutSessions->create([
        'amount' => 1050,
        'currency' => 'AZN',
        'order_id' => $orderId,
        'description' => 'Demo order ' . $orderId,
        'success_url' => 'http://localhost:8000/?paid=' . $orderId,
        'cancel_url' => 'http://localhost:8000/?cancelled=' . $orderId,
    ], ['idempotency_key' => $orderId . '-1']);
} catch (\Maxfi\Exception\MaxfiException $e) {
    http_response_code(502);
    echo 'Payment page is unavailable: ' . htmlspecialchars($e->getMessage())
        . ' (request ' . htmlspecialchars((string) $e->getRequestId()) . ')';
    exit;
}

// In a real shop: store $session['id'] with the order and confirm payment by webhook.
header('Location: ' . $session['checkout_url'], true, 303);
