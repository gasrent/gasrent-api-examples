"""Public endpoints, no API key: GET /api/v1/health and GET /api/v1/prices.

Note: GET /api/v1/prices is public but not yet in https://gasrent.click/api.html — fields may change; the quote endpoint is the authoritative price. bandwidth.min_volume is the smallest currently available supplier package; the documented bandwidth order range is 1-100000.
"""
from client import api

print("health:", api("/health", auth=False))

prices = api("/prices", auth=False)
print("updated_at:", prices.get("updated_at"), "currency:", prices.get("currency"))
for resource in ("energy", "bandwidth"):
    r = prices.get(resource)
    if not r:
        continue
    print(f"\n{resource} (volume {r['min_volume']}..{r['max_volume']})")
    for t in r["tiers"]:
        print(f"  {t['duration']:>4}  volume={t['volume']:<8} price_trx={t['price_trx']:<12} price_sun={t['price_sun']}")
