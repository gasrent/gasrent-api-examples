"""Bandwidth: POST /api/v1/bandwidth/quote, POST /api/v1/bandwidth, GET /api/v1/bandwidth/{order_id}.

Same key and TRX balance as energy, but separate orders. The address is never activated.
"""
import os
import sys
import time
import uuid

from client import api

address = os.environ.get("TRON_ADDRESS")
req = {"volume": 1000, "duration": "1h"}  # volume 1..100000; duration 5m | 1h | 1d | 3d | 7d

quote_body = dict(req, address=address) if address else dict(req)
print("quote:", api("/bandwidth/quote", method="POST", body=quote_body))

if "--order" not in sys.argv:
    print("Run with --order to place the bandwidth order.")
    sys.exit(0)
if not address:
    sys.exit("Set TRON_ADDRESS")

order = api("/bandwidth", method="POST",
            body=dict(req, address=address, idempotency_key=f"bandwidth-{uuid.uuid4()}"))
print("created:", order)
while order["status"] == "Pending":
    time.sleep(3)
    order = api(f"/bandwidth/{order['order_id']}")
    print("status:", order["status"])
print("final:", order)
