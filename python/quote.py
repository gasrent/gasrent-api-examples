"""POST /api/v1/quote: price only, does not charge the balance."""
import os

from client import api

body = {
    "volume": 65000,        # 65000..4000000
    "duration": "1h",       # 15m | 1h | 1d | 3d
    "no_activation": True,  # inactive address -> 400 inactive_address
}
if os.environ.get("TRON_ADDRESS"):
    body["address"] = os.environ["TRON_ADDRESS"]

# {volume, duration, price_trx, price_sun, activation}
print(api("/quote", method="POST", body=body))
