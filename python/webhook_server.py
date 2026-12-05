"""Receives gasrent webhooks. X-Signature = hex HMAC-SHA256 of the raw body, keyed with your secret."""
import hashlib
import hmac
import json
import os

from flask import Flask, request

SECRET = os.environ.get("GASRENT_WEBHOOK_SECRET", "")
if len(SECRET) < 16:
    raise SystemExit("Set GASRENT_WEBHOOK_SECRET (>= 16 chars)")

app = Flask(__name__)


@app.post("/gasrent/webhook")
def webhook():
    raw = request.get_data()  # raw bytes, never re-serialized JSON
    expected = hmac.new(SECRET.encode(), raw, hashlib.sha256).hexdigest()
    got = request.headers.get("X-Signature", "")
    if not hmac.compare_digest(got, expected):
        return "", 401

    evt = json.loads(raw)
    # Deliveries are retried on non-2xx, so keep this handler idempotent.
    if evt.get("event") == "order.created":
        # status is Pending here; wait for order.filled or order.cancelled.
        print("energy order created", evt["order_id"], evt.get("status"))
    elif evt.get("event") == "order.filled":
        # Look up your job by idempotency_key or order_id, then send USDT.
        print("energy filled", evt["order_id"], evt.get("idempotency_key"), evt.get("txid"))
    elif evt.get("event") == "order.cancelled":
        print("energy cancelled", evt["order_id"])
    elif evt.get("event") in ("bandwidth.filled", "bandwidth.cancelled"):
        print(evt["event"], evt["order_id"], evt.get("volume"), evt.get("duration"))
    elif evt.get("event") == "topup.credited":
        # evt["currency"] is trx or usdt: the balance that was credited.
        print("top-up credited", evt["topup_id"], evt.get("amount_trx"), evt.get("currency"))
    elif evt.get("event") in ("activation.filled", "activation.cancelled"):
        print(evt["event"], evt["activation_id"], evt.get("address"))
    else:
        # Also sent: *.created events, withdrawal.* and exchange.* (see openapi.json).
        print("event", evt.get("event"))
    return "", 200


if __name__ == "__main__":
    app.run(port=int(os.environ.get("PORT", "3000")))
