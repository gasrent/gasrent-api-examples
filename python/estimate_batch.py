"""One sender, 1 to 20 recipients: POST /api/v1/energy with to_addresses, then price the missing energy.

Read only: nothing is bought. The service adds up the energy of every transfer, so one order covers the batch.
An address may repeat, each repeat is one more transfer. A recipient that holds no USDT costs more on its first transfer.

Env: GASRENT_KEY, SENDER_ADDRESS, RECIPIENT_ADDRESSES (comma separated), optional PREPARE=1 (sender not active
or without USDT yet), DURATION (default 1h).
"""
import os
import sys

from client import api

sender = os.environ.get("SENDER_ADDRESS")
recipients = [a.strip() for a in os.environ.get("RECIPIENT_ADDRESSES", "").split(",") if a.strip()]
if not sender or not recipients:
    sys.exit("Set SENDER_ADDRESS and RECIPIENT_ADDRESSES")
if len(recipients) > 20:
    sys.exit("At most 20 recipients per call (400 too_many_addresses)")

body = {"from_address": sender, "to_addresses": recipients}
if os.environ.get("PREPARE") == "1":
    body["prepare"] = True
est = api("/energy", method="POST", body=body)

for t in est.get("transfers", []):
    print(f"{t['to_address']}  required_energy={t['required_energy']}  repeat_energy={t['repeat_energy']}")
missing = est["required_energy"] - est["available_energy"]
print({
    "required_energy": est["required_energy"],
    "available_energy": est["available_energy"],
    "missing": missing,
    "required_bandwidth": est["required_bandwidth"],
    "available_bandwidth": est["available_bandwidth"],
})

if missing <= 0:
    print("The sender already has enough energy.")
else:
    quote = api("/quote", method="POST", body={
        "volume": max(missing, 30000), "duration": os.environ.get("DURATION", "1h"),
        "address": sender, "no_activation": True})
    print("quote for the missing energy:", quote)
