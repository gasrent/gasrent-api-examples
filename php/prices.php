<?php
// Public endpoints, no API key: GET /api/v1/health and GET /api/v1/prices
declare(strict_types=1);
require __DIR__ . '/client.php';

show('health:', api('/health', auth: false));

$prices = api('/prices', auth: false);
echo 'updated_at: ', $prices['updated_at'] ?? '', ' currency: ', $prices['currency'] ?? '', "\n";
foreach (['energy', 'bandwidth'] as $resource) {
    $r = $prices[$resource] ?? null;
    if (!$r) {
        continue;
    }
    echo "\n$resource (volume {$r['min_volume']}..{$r['max_volume']})\n";
    foreach ($r['tiers'] as $t) {
        printf("  %4s  volume=%-8s price_trx=%-12s price_sun=%s\n",
            $t['duration'], $t['volume'], $t['price_trx'], $t['price_sun']);
    }
}
