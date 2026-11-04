<?php
// POST /api/v1/order with an idempotency key, then poll GET /api/v1/order/{order_id}.
declare(strict_types=1);
require __DIR__ . '/client.php';

$address = env('TRON_ADDRESS') ?? exit("Set TRON_ADDRESS\n");
// 8..128 chars. Persist it with your job so a retry reuses the same key.
$idempotencyKey = env('IDEMPOTENCY_KEY') ?? 'order-' . uuid4();

$body = [
    'address' => $address,
    'volume' => 65000,
    'duration' => '1h',
    'no_activation' => true,
    'idempotency_key' => $idempotencyKey,
];

for ($attempt = 1; ; $attempt++) {
    try {
        $order = api('/order', 'POST', $body);
        break;
    } catch (GasrentError $e) {
        // 503 unavailable: safe to resend with the same key.
        if ($e->status === 503 && $attempt < 5) {
            sleep(2 * $attempt);
            continue;
        }
        throw $e;
    }
}
show('created:', $order);

$deadline = time() + 600;
while ($order['status'] === 'Pending') {
    if (time() > $deadline) {
        fwrite(STDERR, "Timed out waiting for order\n");
        exit(1);
    }
    sleep(3);
    $order = api('/order/' . rawurlencode((string) $order['order_id']));
    echo 'status: ', $order['status'], "\n";
}

if ($order['status'] === 'Filled') {
    echo 'Filled, txid: ', $order['txid'] ?? '', " - now send the USDT transfer.\n";
} else {
    show('Cancelled:', $order);
    exit(1);
}
