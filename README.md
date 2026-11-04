# gasrent API examples

[gasrent](https://gasrent.click) is a TRON energy and bandwidth rental aggregator: you ask for an amount and a duration, and it fills the order from the lowest offer it finds, so USDT (TRC20) transfers don't burn TRX. Everything goes through a plain JSON REST API — no SDK required.

This repo holds small, copy-pasteable examples in **Node.js**, **Python** and **PHP**.

## Quick start

```bash
# Node.js (18+)
cd node
npm install
cp .env.example .env        # fill in GASRENT_KEY, TRON_ADDRESS, ...
node prices.js              # public, no key needed
node --env-file=.env quote.js

# Python (3.9+)
cd python
python3 -m venv .venv && source .venv/bin/activate && pip install -r requirements.txt
python prices.py            # public, no key needed
GASRENT_KEY=... python quote.py

# PHP (8.1+, ext-curl, ext-json)
cd php
cp .env.example .env        # client.php loads it automatically
php prices.php              # public, no key needed
php quote.php
php -S 0.0.0.0:3000 webhook.php   # local webhook receiver
```

An API key (sent as the `X-API-KEY` header) is issued in the account cabinet at [gasrent.click](https://gasrent.click). Ordering needs a prepaid balance.

## Examples

| What | Node.js | Python | PHP |
|---|---|---|---|
| Health check + price tiers (`GET /api/v1/prices`: public, no key; not yet in api.html — fields may change; the quote endpoint is the authoritative price) | `node/prices.js` | `python/prices.py` | `php/prices.php` |
| Energy quote (`POST /api/v1/quote`) | `node/quote.js` | `python/quote.py` | `php/quote.php` |
| Energy order with idempotency key + polling | `node/order.js` | `python/order.py` | `php/order.php` |
| Bandwidth quote / order (`--order`) | `node/bandwidth.js` | `python/bandwidth.py` | `php/bandwidth.php` |
| Webhook receiver with HMAC-SHA256 verification | `node/webhook-server.js` | `python/webhook_server.py` | `php/webhook.php` |
| Estimate USDT transfer energy (TronWeb v6) | `node/estimate-energy.js` | — | — |

## API flow

1. **Prices** — `GET /api/v1/prices` shows current tiers for energy and bandwidth. Public, no key; not yet in [api.html](https://gasrent.click/api.html) — fields may change; the quote endpoint is the authoritative price. Its `bandwidth.min_volume` reflects the smallest currently available supplier package, while the documented bandwidth order range is 1–100000.
2. **Quote** — `POST /api/v1/quote` with `volume` (65000–4000000), `duration` (`15m`, `1h`, `1d`, `3d`), and optionally `address`. Nothing is charged. The examples send `no_activation: true`, so an inactive address returns `400 inactive_address` instead of a different price.
3. **Order** — `POST /api/v1/order` with `address`, `volume`, `duration`, `no_activation: true` and an `idempotency_key` (8–128 chars, or the `X-Idempotency-Key` header). Resending the same key and body returns the original result, so retries never charge twice.
4. **Wait for `Filled`** — poll `GET /api/v1/order/{order_id}` until `status` is `Filled` or `Cancelled`, or receive the `order.filled` / `order.cancelled` webhook (register the URL and secret with `POST /api/v1/webhook` or in the cabinet).
5. **Send USDT** — once the energy is delegated, broadcast your transfer.

Bandwidth works the same way with `POST /api/v1/bandwidth/quote`, `POST /api/v1/bandwidth` and `GET /api/v1/bandwidth/{order_id}` (volume 1–100000, durations `5m`, `1h`, `1d`, `3d`, `7d`); its webhooks are `bandwidth.filled` / `bandwidth.cancelled`.

Errors come back as `{"error_code":"..."}` with a non-200 status.

### Webhook signature

`X-Signature` is the hex HMAC-SHA256 of the **raw body bytes**, keyed with your webhook secret (at least 16 characters). Verify against the raw bytes, compare in constant time, and keep the handler idempotent: any non-2xx response is retried.

## Environment variables

| Variable | Used by | Meaning |
|---|---|---|
| `GASRENT_KEY` | quote, order, bandwidth | API key (`X-API-KEY`) |
| `GASRENT_BASE` | all | Base URL, default `https://gasrent.click/api/v1` |
| `TRON_ADDRESS` | quote, order, bandwidth | Address that receives energy / bandwidth |
| `IDEMPOTENCY_KEY` | order | Optional fixed key (otherwise a random one is generated) |
| `GASRENT_WEBHOOK_SECRET` | webhook server | Webhook HMAC secret |
| `PORT` | webhook server (Node/Python) | Listen port, default 3000 |
| `TRONGRID_KEY` | estimate-energy | Optional TronGrid API key |
| `SENDER_ADDRESS`, `RECIPIENT_ADDRESS`, `USDT_AMOUNT_UNITS` | estimate-energy | Transfer to simulate (amount in 6-decimal units) |

## Links

- API docs: https://gasrent.click/api.html
- Article: [Stop burning TRX on USDT transfers: estimate energy with TronWeb and rent it via API](https://dev.to/gasrent/stop-burning-trx-on-usdt-transfers-estimate-energy-with-tronweb-and-rent-it-via-api-33cf)
- Partner program: https://gasrent.click/affiliate — a share of gasrent's margin on referred orders is credited to your TRX balance.

## License

MIT
