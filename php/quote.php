<?php
// POST /api/v1/quote: price only, does not charge the balance.
declare(strict_types=1);
require __DIR__ . '/client.php';

$body = [
    'volume' => 65000,        // 65000..4000000
    'duration' => '1h',       // 15m | 1h | 1d | 3d
    'no_activation' => true,  // inactive address -> 400 inactive_address
];
if ($address = env('TRON_ADDRESS')) {
    $body['address'] = $address;
}

// {volume, duration, price_trx, price_sun, activation}
show('quote:', api('/quote', 'POST', $body));
