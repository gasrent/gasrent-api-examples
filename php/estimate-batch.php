<?php
// One sender, 1 to 20 recipients: POST /api/v1/energy with to_addresses, then price the missing energy.
// Read only: nothing is bought. The service adds up the energy of every transfer, so one order covers the batch.
// An address may repeat, each repeat is one more transfer. A recipient that holds no USDT costs more on its first transfer.
//
// Env: GASRENT_KEY, SENDER_ADDRESS, RECIPIENT_ADDRESSES (comma separated), optional PREPARE=1 (sender not active
// or without USDT yet), DURATION (default 1h).
declare(strict_types=1);
require __DIR__ . '/client.php';

$sender = env('SENDER_ADDRESS');
$recipients = array_values(array_filter(array_map('trim', explode(',', env('RECIPIENT_ADDRESSES') ?? ''))));
if ($sender === null || $recipients === []) {
    fwrite(STDERR, "Set SENDER_ADDRESS and RECIPIENT_ADDRESSES\n");
    exit(1);
}
if (count($recipients) > 20) {
    fwrite(STDERR, "At most 20 recipients per call (400 too_many_addresses)\n");
    exit(1);
}

$body = ['from_address' => $sender, 'to_addresses' => $recipients];
if (env('PREPARE') === '1') {
    $body['prepare'] = true;
}
$est = api('/energy', 'POST', $body);

foreach ($est['transfers'] ?? [] as $t) {
    echo "{$t['to_address']}  required_energy={$t['required_energy']}  repeat_energy={$t['repeat_energy']}\n";
}
$missing = $est['required_energy'] - $est['available_energy'];
show('estimate:', [
    'required_energy' => $est['required_energy'],
    'available_energy' => $est['available_energy'],
    'missing' => $missing,
    'required_bandwidth' => $est['required_bandwidth'],
    'available_bandwidth' => $est['available_bandwidth'],
]);

if ($missing <= 0) {
    echo "The sender already has enough energy.\n";
} else {
    show('quote for the missing energy:', api('/quote', 'POST', [
        'volume' => max($missing, 30000), 'duration' => env('DURATION', '1h'),
        'address' => $sender, 'no_activation' => true]));
}
