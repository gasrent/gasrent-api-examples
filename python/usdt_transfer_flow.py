"""Scenario: buy energy before broadcasting a signed USDT (TRC20) transfer.

  1. POST /api/v1/energy       how much energy the transfer needs and how much the sender already has
  2. POST /api/v1/quote        price of the missing energy (nothing is charged)
  3. POST /api/v1/order        buy it, with an idempotency key
  4. GET  /api/v1/order/{id}   poll until status is Filled (or Cancelled), with a timeout
  5. broadcast your signed transaction(s) to a Tron node

Without --execute it stops after step 2: nothing is bought and nothing is broadcast.
With --execute it spends TRX from your gasrent balance and broadcasts the signed transaction.

The energy goes to the SENDER address, because the sender pays for the transfer.

Env: GASRENT_KEY, SENDER_ADDRESS, RECIPIENT_ADDRESS (or RECIPIENT_ADDRESSES, comma separated, 1 to 20),
     SIGNED_TX_FILE (JSON of one signed transaction, or a list of them, in the same order as the recipients),
     optional: DURATION (default 15m), ORDER_TIMEOUT_SEC (default 300), MAX_PRICE_TRX (abort above it),
     IDEMPOTENCY_KEY, TRON_NODE (default https://api.trongrid.io), TRONGRID_KEY.

A signed Tron transaction expires. Build it with a long expiration and sign it offline. This script refuses
to buy energy when the transaction would expire before the order timeout.
"""
import json
import os
import sys
import time
import uuid

import requests

from client import GasrentError, api

MIN_ENERGY = 30000    # smallest energy order
MAX_ENERGY = 4000000  # largest energy order
execute = "--execute" in sys.argv

sender = os.environ.get("SENDER_ADDRESS")
recipients = [a.strip() for a in (os.environ.get("RECIPIENT_ADDRESSES") or os.environ.get("RECIPIENT_ADDRESS") or "").split(",") if a.strip()]
if not sender or not recipients:
    sys.exit("Set SENDER_ADDRESS and RECIPIENT_ADDRESS (or RECIPIENT_ADDRESSES)")
if len(recipients) > 20:
    sys.exit("POST /api/v1/energy takes at most 20 recipients")

duration = os.environ.get("DURATION", "15m")  # 15m | 1h | 1d | 3d
timeout_s = int(os.environ.get("ORDER_TIMEOUT_SEC", "300"))
max_price = float(os.environ["MAX_PRICE_TRX"]) if os.environ.get("MAX_PRICE_TRX") else None
tron_node = os.environ.get("TRON_NODE", "https://api.trongrid.io").rstrip("/")
tron_headers = {"TRON-PRO-API-KEY": os.environ["TRONGRID_KEY"]} if os.environ.get("TRONGRID_KEY") else {}


# ---- signed transactions ---------------------------------------------------
def load_signed_txs():
    path = os.environ.get("SIGNED_TX_FILE")
    if not path:
        if execute:
            sys.exit("Set SIGNED_TX_FILE to broadcast")
        return []
    with open(path, encoding="utf-8") as f:
        parsed = json.load(f)
    txs = parsed if isinstance(parsed, list) else [parsed]
    for tx in txs:
        if not tx.get("txID") or not tx.get("raw_data", {}).get("expiration") or not tx.get("signature"):
            sys.exit("SIGNED_TX_FILE must hold signed transactions (txID, raw_data, signature)")
    if len(txs) != len(recipients):
        sys.exit(f"Got {len(txs)} signed transaction(s) for {len(recipients)} recipient(s)")
    return txs


def assert_not_expired(txs, margin_s):
    for tx in txs:
        if tx["raw_data"]["expiration"] / 1000 - time.time() < margin_s:
            sys.exit(f"Transaction {tx['txID']} expires too soon. Rebuild it with a longer expiration and sign it again.")


# ---- gasrent calls with small retries --------------------------------------
def transient(e):
    # 429 rate_limited, 503 unavailable / offers_rejected, or a network error
    return isinstance(e, requests.RequestException) or (isinstance(e, GasrentError) and e.status in (429, 503))


def with_retry(fn, attempts=5):
    for i in range(1, attempts + 1):
        try:
            return fn()
        except (GasrentError, requests.RequestException) as e:
            if not transient(e) or i >= attempts:
                raise
            time.sleep(2 * i)


def estimate():
    target = {"to_address": recipients[0]} if len(recipients) == 1 else {"to_addresses": recipients}
    body = {"from_address": sender, **target}
    try:
        return with_retry(lambda: api("/energy", method="POST", body=body))
    except GasrentError as e:
        # The sender holds no USDT yet, or is not activated yet: ask for a prepared estimate instead.
        if e.error_code in ("insufficient_usdt", "inactive_address"):
            print(f"estimate: {e.error_code}, retrying with prepare: true")
            return with_retry(lambda: api("/energy", method="POST", body={**body, "prepare": True}))
        raise


def broadcast(tx):
    r = requests.post(f"{tron_node}/wallet/broadcasttransaction", json=tx, headers=tron_headers, timeout=30)
    try:
        out = r.json()
    except ValueError:
        out = {}
    if not r.ok or out.get("result") is not True:
        msg = bytes.fromhex(out["message"]).decode("utf-8", "replace") if out.get("message") else ""
        sys.exit(f"Broadcast failed: {out.get('code', r.status_code)} {msg}".strip())
    return out.get("txid") or tx["txID"]


def wait_receipt(txid, wait_s=90):
    end = time.time() + wait_s
    while time.time() < end:
        time.sleep(3)
        try:
            info = requests.post(f"{tron_node}/wallet/gettransactioninfobyid", json={"value": txid},
                                 headers=tron_headers, timeout=15).json()
        except (requests.RequestException, ValueError):
            continue
        if info.get("id"):  # empty object until the transaction is in a block
            return info
    return None


# ---- main -------------------------------------------------------------------
txs = load_signed_txs()

est = estimate()
missing = est["required_energy"] - est["available_energy"]
print("estimate:", {k: est.get(k) for k in ("required_energy", "available_energy", "required_bandwidth", "available_bandwidth", "active")})
if est["available_bandwidth"] < est["required_bandwidth"]:
    print("note: not enough bandwidth, the sender burns TRX for the rest. See bandwidth.py to rent it.")

if missing <= 0:
    print("The sender already has enough energy, nothing to buy.")
else:
    volume = min(max(missing, MIN_ENERGY), MAX_ENERGY)
    quote = with_retry(lambda: api("/quote", method="POST", body={
        "volume": volume, "duration": duration, "address": sender, "no_activation": True}))
    print("quote:", quote)
    if max_price is not None and float(quote["price_trx"]) > max_price:
        sys.exit(f"Quote {quote['price_trx']} TRX is above MAX_PRICE_TRX, aborting")
    if not execute:
        sys.exit("Dry run. Add --execute to buy the energy and broadcast.")

    assert_not_expired(txs, timeout_s + 30)

    balance = with_retry(lambda: api("/balance?saved=0"))
    if float(balance["balance"]) < float(quote["price_trx"]):
        sys.exit(f"TRX balance {balance['balance']} is below the quote {quote['price_trx']}. Top up first (topup.py).")

    # 8..128 chars. Persist it with your job so a retry reuses the same key and never pays twice.
    idempotency_key = os.environ.get("IDEMPOTENCY_KEY") or f"transfer-{uuid.uuid4()}"
    print("idempotency_key:", idempotency_key)
    body = {"address": sender, "volume": volume, "duration": duration, "no_activation": True,
            "idempotency_key": idempotency_key}
    try:
        order = with_retry(lambda: api("/order", method="POST", body=body))
    except GasrentError as e:
        if e.error_code == "insufficient_balance":
            sys.exit("Not enough TRX on the gasrent balance")
        if e.error_code == "inactive_address":
            sys.exit("The sender is not activated. Activate it first (POST /api/v1/activation).")
        raise
    print("created:", order)

    # Pending -> Filled | Cancelled. A webhook (order.filled) works too, see webhook_server.py.
    deadline = time.time() + timeout_s
    failures = 0
    while order["status"] == "Pending":
        if time.time() > deadline:
            sys.exit(f"Timed out. Order {order['order_id']} is still Pending, check it later. Nothing was broadcast.")
        time.sleep(3)
        try:
            order = api(f"/order/{order['order_id']}")
            failures = 0
        except (GasrentError, requests.RequestException) as e:
            failures += 1
            if not transient(e) or failures >= 5:
                raise
        print("status:", order["status"])
    if order["status"] != "Filled":
        sys.exit(f"Order {order['status']}: {order}. Nothing was broadcast.")
    print("Filled, delegation txid:", order.get("txid"))

if not execute:
    sys.exit("Dry run. Nothing to buy. Add --execute to broadcast.")

# Broadcast right after the energy lands.
assert_not_expired(txs, 5)
for tx in txs:
    txid = broadcast(tx)
    print("broadcast ok:", txid)
    info = wait_receipt(txid)
    if not info:
        print("no receipt yet, check the transaction later")
    else:
        receipt = info.get("receipt", {})
        print("receipt:", receipt.get("result", "SUCCESS"), "energy_usage_total:", receipt.get("energy_usage_total", 0),
              "energy_fee:", receipt.get("energy_fee", 0))
