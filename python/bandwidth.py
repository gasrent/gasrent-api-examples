"""Bandwidth: POST /api/v1/bandwidth/quote, POST /api/v1/bandwidth, GET /api/v1/bandwidth/{order_id}.

Same key and TRX balance as energy, but separate orders. The address is never activated.
"""
import os
import sys
import time
import uuid

from client import GasrentError, api

address = os.environ.get("TRON_ADDRESS")
req = {"volume": 1000, "duration": "1h"}  # volume 1..100000; duration 5m | 1h | 1d | 3d | 7d

quote_body = dict(req, address=address) if address else dict(req)
print("quote:", api("/bandwidth/quote", method="POST", body=quote_body))

if "--order" not in sys.argv:
    print("Run with --order to place the bandwidth order.")
    sys.exit(0)
if not address:
    sys.exit("Set TRON_ADDRESS")

# 8..128 chars. Persist it with your job so a retry reuses the same key.
body = dict(req, address=address, idempotency_key=f"bandwidth-{uuid.uuid4()}")
for attempt in range(1, 6):
    try:
        order = api("/bandwidth", method="POST", body=body)
        break
    except GasrentError as e:
        # 503 unavailable: safe to resend with the same key.
        if e.status == 503 and attempt < 5:
            time.sleep(2 * attempt)
            continue
        raise
print("created:", order)
deadline = time.monotonic() + 10 * 60
while order["status"] == "Pending":
    if time.monotonic() > deadline:
        raise TimeoutError("Timed out waiting for order")
    time.sleep(3)
    order = api(f"/bandwidth/{order['order_id']}")
    print("status:", order["status"])
print("final:", order)
