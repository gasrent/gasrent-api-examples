<?php
// Bandwidth: POST /api/v1/bandwidth/quote, POST /api/v1/bandwidth, GET /api/v1/bandwidth/{order_id}.
// Same key and TRX balance as energy, but separate orders. The address is never activated.
declare(strict_types=1);
require __DIR__ . '/client.php';

$address = env('TRON_ADDRESS');
$req = ['volume' => 1000, 'duration' => '1h']; // volume 1..100000; duration 5m | 1h | 1d | 3d | 7d

show('quote:', api('/bandwidth/quote', 'POST', $address ? $req + ['address' => $address] : $req));

if (!in_array('--order', $argv, true)) {
    echo "Run with --order to place the bandwidth order.\n";
    exit(0);
}
if (!$address) {
    fwrite(STDERR, "Set TRON_ADDRESS\n");
    exit(1);
}

$order = api('/bandwidth', 'POST', $req + ['address' => $address, 'idempotency_key' => 'bandwidth-' . uuid4()]);
show('created:', $order);
$deadline = time() + 600;
while ($order['status'] === 'Pending') {
    if (time() > $deadline) {
        fwrite(STDERR, "Timed out waiting for order\n");
        exit(1);
    }
    sleep(3);
    $order = api('/bandwidth/' . rawurlencode((string) $order['order_id']));
    echo 'status: ', $order['status'], "\n";
}
show('final:', $order);
