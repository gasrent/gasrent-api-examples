# gasrent API examples

[gasrent](https://gasrent.click) is a TRON energy and bandwidth rental aggregator: you ask for an amount and a duration, and it fills the order from the lowest offer it finds, so USDT (TRC20) transfers don't burn TRX. Everything goes through a plain JSON REST API, no SDK required.

This repo holds small, copy-pasteable examples in **Node.js**, **Python** and **PHP**.

## Quick start

```bash
# Node.js (18+)
cd node
npm install
cp .env.example .env        # fill in GASRENT_KEY, TRON_ADDRESS, ...
node prices.js              # public, no key needed
node --env-file=.env quote.js
node --env-file=.env usdt-transfer-flow.js   # dry run: estimate and quote only

# Python (3.9+)
cd python
python3 -m venv .venv && source .venv/bin/activate && pip install -r requirements.txt
python prices.py            # public, no key needed
GASRENT_KEY=... python quote.py
python usdt_transfer_flow.py    # dry run: estimate and quote only (env vars as in the table below)

# PHP (8.1+, ext-curl, ext-json)
cd php
cp .env.example .env        # client.php loads it automatically
php prices.php              # public, no key needed
php quote.php
php -S 0.0.0.0:3000 webhook.php   # local webhook receiver
```

An API key (sent as the `X-API-KEY` header) is issued in the account cabinet at [gasrent.click](https://gasrent.click). Ordering needs a prepaid balance, which you can top up in TRX or USDT (see below).

## Examples

| What | Node.js | Python | PHP |
|---|---|---|---|
| Health check + price tiers (`GET /api/v1/prices`: public, no key; not yet in api.html, fields may change; the quote endpoint is the authoritative price) | `node/prices.js` | `python/prices.py` | `php/prices.php` |
| Energy quote (`POST /api/v1/quote`) | `node/quote.js` | `python/quote.py` | `php/quote.php` |
| Energy order with idempotency key + polling | `node/order.js` | `python/order.py` | `php/order.php` |
| Bandwidth quote / order (`--order`) | `node/bandwidth.js` | `python/bandwidth.py` | `php/bandwidth.php` |
| **Scenario:** buy energy, then broadcast a signed USDT (TRC20) transfer (`--execute` to spend and broadcast) | `node/usdt-transfer-flow.js` | `python/usdt_transfer_flow.py` | `php/usdt-transfer-flow.php` |
| Estimate energy for one sender and 1 to 20 recipients (`POST /api/v1/energy`, read only) | `node/estimate-batch.js` | `python/estimate_batch.py` | `php/estimate-batch.php` |
| Balance top-up in TRX or USDT (`--open`, `--wait`) | `node/topup.js` | `python/topup.py` | `php/topup.php` |
| Webhook receiver with HMAC-SHA256 verification | `node/webhook-server.js` | `python/webhook_server.py` | `php/webhook.php` |
| Estimate USDT transfer energy offline with TronWeb v6 (`triggerConstantContract`) | `node/estimate-energy.js` | n/a | n/a |

Every script that can spend or open something is read only until you pass its flag (`--order`, `--execute`, `--open`).

## API flow

The machine readable spec is [openapi.json](https://gasrent.click/openapi.json) (public, no key). The human reference is [api.html](https://gasrent.click/api.html).

1. **Prices**: `GET /api/v1/prices` shows current tiers for energy and bandwidth. Public, no key; not yet in [api.html](https://gasrent.click/api.html), fields may change; the quote endpoint is the authoritative price. Its `bandwidth.min_volume` reflects the smallest currently available supplier package, while the documented bandwidth order range is 1 to 100000.
2. **Estimate**: `POST /api/v1/energy` with `from_address` and `to_address` (or `to_addresses`, 1 to 20 items) returns `required_energy`, `available_energy` and the bandwidth figures for USDT transfers from that sender. It buys nothing and returns no price. Roughly 65000 energy is needed when the recipient already holds USDT and roughly 131000 when it does not, so read the real figure instead of guessing. With `prepare: true` the sender is not read at all, so energy can be rented before the USDT arrives or before the address is activated.
3. **Quote**: `POST /api/v1/quote` with `volume` (30000 to 4000000), `duration` (`15m`, `1h`, `1d`, `3d`), and optionally `address`. Nothing is charged. The examples send `no_activation: true`, so an inactive address returns `400 inactive_address` instead of a different price.
4. **Order**: `POST /api/v1/order` with `address`, `volume`, `duration`, `no_activation: true` and an `idempotency_key` (8 to 128 chars, or the `X-Idempotency-Key` header). Resending the same key and body returns the original result, so retries never charge twice. One order delegates energy to one address.
5. **Wait for `Filled`**: poll `GET /api/v1/order/{order_id}` until `status` is `Filled` or `Cancelled`, or receive the `order.filled` / `order.cancelled` webhook (register the URL and secret with `POST /api/v1/webhook` or in the cabinet). `Pending` means the charge is held and the delegation is not confirmed yet. A `Cancelled` order returns the energy part of the charge.
6. **Send USDT**: once the energy is delegated, broadcast your transfer.

Bandwidth works the same way with `POST /api/v1/bandwidth/quote`, `POST /api/v1/bandwidth` and `GET /api/v1/bandwidth/{order_id}` (volume 1 to 100000, durations `5m`, `1h`, `1d`, `3d`, `7d`); its webhooks are `bandwidth.filled` / `bandwidth.cancelled`.

Errors come back as `{"error_code":"..."}` with a non-200 status. The ones the examples handle: `insufficient_balance` (402), `inactive_address`, `insufficient_usdt`, `too_many_addresses`, `too_many_topups`, `conflict` (409, same idempotency key with another body), `rate_limited` (429) and the retryable `503` codes `unavailable` and `offers_rejected`.

### Scenario: buy energy before broadcasting a signed USDT transfer

`usdt-transfer-flow` (Node.js, Python, PHP) runs the whole path:

1. estimate the energy of the transfer with `POST /api/v1/energy` (falls back to `prepare: true` when the sender holds no USDT yet), and subtract what the sender already has;
2. quote the missing energy (at least the 30000 minimum) and stop there unless you pass `--execute`;
3. check the balance, create the order with an idempotency key, then poll until `Filled` (a timeout and transient errors are handled; on `Cancelled` or a timeout nothing is broadcast);
4. broadcast the signed transaction with `POST /wallet/broadcasttransaction` on a Tron node (TronGrid by default) and wait for the receipt.

The energy is rented for the sender, because the sender pays for the transfer. A signed Tron transaction expires, so build it with a long expiration (for example with TronWeb `extendExpiration`) and sign it offline; the script refuses to buy energy when the transaction would expire before the order timeout. The script never holds a private key. Prefer a webhook over polling in a service: the same flow works with `order.filled`.

### One sender, up to 20 recipients

`POST /api/v1/energy` accepts `to_addresses` (1 to 20 addresses; the same address may repeat and each repeat is one more transfer). The service sums the energy of every transfer, counting the first transfer to a recipient without USDT at the higher figure, so a single order for the sender covers the whole batch. See `estimate-batch` for the estimate and quote, and `usdt-transfer-flow` with `RECIPIENT_ADDRESSES` and a list of signed transactions for the full run.

### Balance top-up in USDT

`POST /api/v1/topup` with `amount_trx` (a whole number of units of the chosen currency, minimum 1, even when the currency is `usdt`), `currency` (`trx` or `usdt`, TRX by default) and an `idempotency_key`. The response has the deposit `address`, the exact `amount_trx` and `expires_at`: send one transfer of exactly that amount (TRC20 for USDT) within 20 minutes. Follow it with `GET /api/v1/topup/{topup_id}`: `pending`, `seen` (on the network, waiting for confirmations), `cooling`, then `credited` or `expired`. `GET /api/v1/topup` lists the unfinished ones, and at most 5 can wait at once. A transfer below the minimum is not credited. The `topup.credited` webhook fires when the balance is credited. `GET /api/v1/balance` returns the TRX and USDT balances. USDT stays a separate balance; energy, bandwidth and activation are paid in TRX.

### Cabinet only

The multi wallet buy page in the cabinet (`https://gasrent.click/cabinet/#/multi`) is a cabinet feature. The public API has no multibuy endpoint: an order is one address. To fill many wallets through the API, place one order per wallet, each with its own idempotency key.

### Webhook signature

`X-Signature` is the hex HMAC-SHA256 of the **raw body bytes**, keyed with your webhook secret (at least 16 characters). Verify against the raw bytes, compare in constant time, and keep the handler idempotent: any non-2xx response is retried (five attempts in total).

Events: `order.created|filled|cancelled`, `bandwidth.created|filled|cancelled`, `activation.created|filled|cancelled`, `topup.credited`, `withdrawal.created|sent|failed` and `exchange.created|sent|failed`. The receivers here log the energy, bandwidth, top-up and activation events.

## Environment variables

| Variable | Used by | Meaning |
|---|---|---|
| `GASRENT_KEY` | all except prices, webhook server, estimate-energy | API key (`X-API-KEY`) |
| `GASRENT_BASE` | all | Base URL, default `https://gasrent.click/api/v1` |
| `TRON_ADDRESS` | quote, order, bandwidth | Address that receives energy / bandwidth |
| `IDEMPOTENCY_KEY` | order, usdt-transfer-flow, topup | Optional fixed key (otherwise a random one is generated) |
| `GASRENT_WEBHOOK_SECRET` | webhook server | Webhook HMAC secret |
| `PORT` | webhook server (Node/Python) | Listen port, default 3000 |
| `TRONGRID_KEY` | estimate-energy, usdt-transfer-flow | Optional TronGrid API key |
| `SENDER_ADDRESS`, `RECIPIENT_ADDRESS`, `USDT_AMOUNT_UNITS` | estimate-energy | Transfer to simulate (amount in 6-decimal units) |
| `SENDER_ADDRESS`, `RECIPIENT_ADDRESS` or `RECIPIENT_ADDRESSES` | usdt-transfer-flow, estimate-batch | Sender (receives the energy) and 1 to 20 recipients, comma separated |
| `SIGNED_TX_FILE` | usdt-transfer-flow | JSON of the signed transaction, or a list of them in recipient order |
| `DURATION`, `ORDER_TIMEOUT_SEC`, `MAX_PRICE_TRX`, `TRON_NODE` | usdt-transfer-flow | Energy duration (default `15m`), polling timeout, optional price guard in TRX, Tron node base URL |
| `PREPARE` | estimate-batch | `1` to estimate for a sender that is not active or holds no USDT yet |
| `TOPUP_AMOUNT`, `TOPUP_CURRENCY` | topup | Whole units to top up with, and `usdt` (default) or `trx` |

## Links

- API docs: https://gasrent.click/api.html
- Article: [Stop burning TRX on USDT transfers: estimate energy with TronWeb and rent it via API](https://dev.to/gasrent/stop-burning-trx-on-usdt-transfers-estimate-energy-with-tronweb-and-rent-it-via-api-33cf)
- Partner program (share of margin): https://gasrent.click/affiliate. A share of gasrent's margin on referred orders is credited to your TRX balance.
- OpenAPI spec: https://gasrent.click/openapi.json
- MCP server for AI agents, with the same key: https://gasrent.click/api.html#mcp

## License

MIT
