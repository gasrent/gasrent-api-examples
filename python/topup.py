"""Top up the gasrent balance with TRX or USDT (TRC20): GET /api/v1/balance, POST /api/v1/topup, GET /api/v1/topup/{id}.

Without --open it only reads: the balances and the top-ups that are still waiting.
With --open it opens a top-up. That charges nothing by itself. You then send one transfer of the returned
amount to the returned address within 20 minutes. This script never sends funds.
Add --wait to poll until the top-up is credited or expires.

Env: GASRENT_KEY, TOPUP_AMOUNT (whole units, minimum 1), TOPUP_CURRENCY (usdt or trx, default usdt), IDEMPOTENCY_KEY.
"""
import calendar
import os
import sys
import time
import uuid

import requests

from client import GasrentError, api

balance = api("/balance?saved=0")
print("balances:", balance["balances"])
print("unfinished top-ups:", len(api("/topup")))  # pending, seen or cooling

if "--open" not in sys.argv:
    print("Run with --open (and TOPUP_AMOUNT) to open a top-up.")
    sys.exit(0)

try:
    amount = int(os.environ["TOPUP_AMOUNT"])
except (KeyError, ValueError):
    amount = 0
if amount < 1:
    sys.exit("Set TOPUP_AMOUNT to a whole number, 1 or more")
currency = os.environ.get("TOPUP_CURRENCY", "usdt")  # usdt | trx

# amount_trx is a JSON integer in whole units of `currency`, even for usdt.
# 8..128 chars. Reuse the same key to retry safely after a dropped connection.
idempotency_key = os.environ.get("IDEMPOTENCY_KEY") or f"topup-{uuid.uuid4()}"
try:
    topup = api("/topup", method="POST", body={"amount_trx": amount, "currency": currency,
                                                "idempotency_key": idempotency_key})
except GasrentError as e:
    if e.error_code == "too_many_topups":
        sys.exit("5 top-ups are already waiting for a transfer, wait for them to finish")
    raise
print(f"Send exactly {topup['amount_trx']} {topup['currency'].upper()} (TRC20 for usdt) to {topup['address']}")
print("before", topup["expires_at"], "topup_id:", topup["topup_id"])

if "--wait" in sys.argv:
    expires = calendar.timegm(time.strptime(topup["expires_at"], "%Y-%m-%dT%H:%M:%SZ"))
    deadline = expires + 600  # the window, plus the cooling period
    last = ""
    while time.time() < deadline:
        time.sleep(15)
        try:
            t = api(f"/topup/{topup['topup_id']}")
        except (GasrentError, requests.RequestException) as e:
            if isinstance(e, requests.RequestException) or e.status in (429, 503):
                continue
            raise
        # pending -> seen (on the network, waiting for confirmations) -> credited, or cooling -> expired
        if t["status"] != last:
            print("status:", t["status"], t.get("confirmations", ""))
        last = t["status"]
        if t["status"] == "credited":
            print("Credited, txid:", t.get("txid"))
            sys.exit(0)
        if t["status"] == "expired":
            sys.exit("Expired, not credited")
    sys.exit("Gave up waiting, check GET /api/v1/topup/" + topup["topup_id"])
