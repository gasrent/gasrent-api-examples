<?php
// Receives gasrent webhooks. X-Signature = hex HMAC-SHA256 of the raw body, keyed with your secret.
// Run locally: php -S 0.0.0.0:3000 webhook.php   (or deploy behind any PHP web server)
declare(strict_types=1);
require __DIR__ . '/client.php';

$secret = (string) env('GASRENT_WEBHOOK_SECRET', '');
if (strlen($secret) < 16) {
    http_response_code(500);
    error_log('Set GASRENT_WEBHOOK_SECRET (>= 16 chars)');
    exit;
}
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    exit;
}

$raw = (string) file_get_contents('php://input'); // raw bytes, never re-serialized JSON
$expected = hash_hmac('sha256', $raw, $secret);
$got = (string) ($_SERVER['HTTP_X_SIGNATURE'] ?? '');
if (!hash_equals($expected, $got)) {
    http_response_code(401);
    exit;
}

$evt = json_decode($raw, true);
if (!is_array($evt)) {
    http_response_code(400);
    exit;
}
// Deliveries are retried on non-2xx, so keep this handler idempotent.
$event = (string) ($evt['event'] ?? '');
switch ($event) {
    case 'order.created':
        // status is Pending here; wait for order.filled or order.cancelled.
        error_log("energy order created {$evt['order_id']} " . ($evt['status'] ?? ''));
        break;
    case 'order.filled':
        // Look up your job by idempotency_key or order_id, then send USDT.
        error_log("energy filled {$evt['order_id']} " . ($evt['idempotency_key'] ?? '') . ' ' . ($evt['txid'] ?? ''));
        break;
    case 'order.cancelled':
        error_log("energy cancelled {$evt['order_id']}");
        break;
    case 'bandwidth.filled':
    case 'bandwidth.cancelled':
        error_log("$event {$evt['order_id']} " . ($evt['volume'] ?? '') . ' ' . ($evt['duration'] ?? ''));
        break;
    case 'topup.credited':
        // currency is trx or usdt: the balance that was credited.
        error_log("top-up credited {$evt['topup_id']} " . ($evt['amount_trx'] ?? '') . ' ' . ($evt['currency'] ?? ''));
        break;
    case 'activation.filled':
    case 'activation.cancelled':
        error_log("$event {$evt['activation_id']} " . ($evt['address'] ?? ''));
        break;
    default:
        // Also sent: *.created events, withdrawal.* and exchange.* (see openapi.json).
        error_log("event $event");
}
http_response_code(200);
