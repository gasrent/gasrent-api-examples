"""Public endpoints, no API key: GET /api/v1/health and GET /api/v1/prices."""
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
