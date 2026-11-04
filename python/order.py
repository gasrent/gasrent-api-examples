"""POST /api/v1/order with an idempotency key, then poll GET /api/v1/order/{order_id}."""
import os
import sys
import time
import uuid

from client import GasrentError, api

address = os.environ.get("TRON_ADDRESS") or sys.exit("Set TRON_ADDRESS")
# 8..128 chars. Persist it with your job so a retry reuses the same key.
idempotency_key = os.environ.get("IDEMPOTENCY_KEY") or f"order-{uuid.uuid4()}"

body = {
    "address": address,
    "volume": 65000,
    "duration": "1h",
    "no_activation": True,
    "idempotency_key": idempotency_key,
}

for attempt in range(1, 6):
    try:
        order = api("/order", method="POST", body=body)
        break
    except GasrentError as e:
        # 503 unavailable: safe to resend with the same key.
        if e.status == 503 and attempt < 5:
            time.sleep(2 * attempt)
            continue
        raise
print("created:", order)

deadline = time.time() + 600
while order["status"] == "Pending":
    if time.time() > deadline:
        sys.exit("Timed out waiting for order")
    time.sleep(3)
    order = api(f"/order/{order['order_id']}")
    print("status:", order["status"])

if order["status"] == "Filled":
    print("Filled, txid:", order.get("txid"), "- now send the USDT transfer.")
else:
    print("Cancelled:", order)
    sys.exit(1)
