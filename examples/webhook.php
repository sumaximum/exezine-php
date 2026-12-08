<?php

/**
 * Webhook endpoint: verify the signature, de-duplicate, react to the event.
 */

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

$payload = (string) file_get_contents('php://input');
$signature = \Maxfi\Webhook::signatureFromServer($_SERVER);

try {
    $event = \Maxfi\Webhook::constructEvent($payload, $signature, (string) getenv('MAXFI_WEBHOOK_SECRET'));
} catch (\Maxfi\Exception\SignatureVerificationException $e) {
    http_response_code(400);
    exit;
}

// De-duplicate: the same event id can arrive more than once.
// if (alreadyProcessed($event['id'])) { http_response_code(200); exit; }

$data = $event['data'];
switch ($event['type']) {
    case 'payment.succeeded':
        // Find the order by $data['order_number'] or $data['session_id'],
        // check $data['amount'] and $data['currency'], then mark it paid.
        break;
    case 'payment.failed':
    case 'payment.expired':
        // Mark the order as not paid.
        break;
    case 'payment.refunded':
        // $data['refund']['amount'], $data['refund']['total_refunded'].
        break;
}

http_response_code(200);
