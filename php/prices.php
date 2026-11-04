<?php
// Public endpoints, no API key: GET /api/v1/health and GET /api/v1/prices
// Note: GET /api/v1/prices is public but not yet in https://gasrent.click/api.html — fields may change; the quote endpoint is the authoritative price. bandwidth.min_volume is the smallest currently available supplier package; the documented bandwidth order range is 1-100000.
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
