// Scenario: buy energy before broadcasting a signed USDT (TRC20) transfer.
//
//   1. POST /api/v1/energy       how much energy the transfer needs and how much the sender already has
//   2. POST /api/v1/quote        price of the missing energy (nothing is charged)
//   3. POST /api/v1/order        buy it, with an idempotency key
//   4. GET  /api/v1/order/{id}   poll until status is Filled (or Cancelled), with a timeout
//   5. broadcast your signed transaction(s) to a Tron node
//
// Without --execute it stops after step 2: nothing is bought and nothing is broadcast.
// With --execute it spends TRX from your gasrent balance and broadcasts the signed transaction.
//
// The energy goes to the SENDER address, because the sender pays for the transfer.
//
// Env: GASRENT_KEY, SENDER_ADDRESS, RECIPIENT_ADDRESS (or RECIPIENT_ADDRESSES, comma separated, 1 to 20),
//      SIGNED_TX_FILE (JSON of one signed transaction, or an array of them, in the same order as the recipients),
//      optional: DURATION (default 15m), ORDER_TIMEOUT_SEC (default 300), MAX_PRICE_TRX (abort above it),
//      IDEMPOTENCY_KEY, TRON_NODE (default https://api.trongrid.io), TRONGRID_KEY.
//
// A signed Tron transaction expires. Build it with a long expiration (for example with
// tronWeb.transactionBuilder.extendExpiration) and sign it offline. This script refuses to buy energy
// when the transaction would expire before the order timeout.
import { readFile } from 'node:fs/promises';
import { randomUUID } from 'node:crypto';
import { api, sleep } from './client.js';

const MIN_ENERGY = 30000;   // smallest energy order
const MAX_ENERGY = 4000000; // largest energy order
const execute = process.argv.includes('--execute');

const sender = process.env.SENDER_ADDRESS;
const recipients = (process.env.RECIPIENT_ADDRESSES || process.env.RECIPIENT_ADDRESS || '')
  .split(',').map((s) => s.trim()).filter(Boolean);
if (!sender || recipients.length === 0) throw new Error('Set SENDER_ADDRESS and RECIPIENT_ADDRESS (or RECIPIENT_ADDRESSES)');
if (recipients.length > 20) throw new Error('POST /api/v1/energy takes at most 20 recipients');

const duration = process.env.DURATION || '15m'; // 15m | 1h | 1d | 3d
const timeoutMs = Number(process.env.ORDER_TIMEOUT_SEC || 300) * 1000;
const maxPrice = process.env.MAX_PRICE_TRX ? Number(process.env.MAX_PRICE_TRX) : null;
const tronNode = (process.env.TRON_NODE || 'https://api.trongrid.io').replace(/\/$/, '');

// ---- signed transactions -------------------------------------------------
async function loadSignedTxs() {
  if (!process.env.SIGNED_TX_FILE) {
    if (execute) throw new Error('Set SIGNED_TX_FILE to broadcast');
    return [];
  }
  const parsed = JSON.parse(await readFile(process.env.SIGNED_TX_FILE, 'utf8'));
  const txs = Array.isArray(parsed) ? parsed : [parsed];
  for (const tx of txs) {
    if (!tx.txID || !tx.raw_data?.expiration || !Array.isArray(tx.signature) || tx.signature.length === 0) {
      throw new Error('SIGNED_TX_FILE must hold signed transactions (txID, raw_data, signature)');
    }
  }
  if (txs.length !== recipients.length) {
    throw new Error(`Got ${txs.length} signed transaction(s) for ${recipients.length} recipient(s)`);
  }
  return txs;
}

function assertNotExpired(txs, marginMs) {
  for (const tx of txs) {
    if (tx.raw_data.expiration - Date.now() < marginMs) {
      throw new Error(`Transaction ${tx.txID} expires too soon. Rebuild it with a longer expiration and sign it again.`);
    }
  }
}

// ---- gasrent calls with small retries -----------------------------------
// Transient: 429 rate_limited, 503 unavailable / offers_rejected, or a network error (no status).
const transient = (e) => e.status === undefined || e.status === 429 || e.status === 503;

async function withRetry(fn, attempts = 5) {
  for (let i = 1; ; i++) {
    try {
      return await fn();
    } catch (e) {
      if (!transient(e) || i >= attempts) throw e;
      await sleep(2000 * i);
    }
  }
}

async function estimate() {
  const target = recipients.length === 1 ? { to_address: recipients[0] } : { to_addresses: recipients };
  try {
    return await withRetry(() => api('/energy', { method: 'POST', body: { from_address: sender, ...target } }));
  } catch (e) {
    // The sender holds no USDT yet, or is not activated yet: ask for a prepared estimate instead.
    if (e.errorCode === 'insufficient_usdt' || e.errorCode === 'inactive_address') {
      console.log(`estimate: ${e.errorCode}, retrying with prepare: true`);
      return await withRetry(() => api('/energy', { method: 'POST', body: { from_address: sender, ...target, prepare: true } }));
    }
    throw e;
  }
}

async function broadcast(tx) {
  const headers = { 'Content-Type': 'application/json' };
  if (process.env.TRONGRID_KEY) headers['TRON-PRO-API-KEY'] = process.env.TRONGRID_KEY;
  const res = await fetch(`${tronNode}/wallet/broadcasttransaction`, {
    method: 'POST', headers, body: JSON.stringify(tx), signal: AbortSignal.timeout(30000),
  });
  const out = await res.json().catch(() => ({}));
  if (!res.ok || out.result !== true) {
    const msg = out.message ? Buffer.from(out.message, 'hex').toString('utf8') : '';
    throw new Error(`Broadcast failed: ${out.code || res.status} ${msg}`.trim());
  }
  return out.txid || tx.txID;
}

async function waitReceipt(txid, waitMs = 90000) {
  const headers = process.env.TRONGRID_KEY ? { 'TRON-PRO-API-KEY': process.env.TRONGRID_KEY } : {};
  const end = Date.now() + waitMs;
  while (Date.now() < end) {
    await sleep(3000);
    try {
      const res = await fetch(`${tronNode}/wallet/gettransactioninfobyid`, {
        method: 'POST', headers: { ...headers, 'Content-Type': 'application/json' },
        body: JSON.stringify({ value: txid }), signal: AbortSignal.timeout(15000),
      });
      const info = await res.json();
      if (info && info.id) return info; // empty object until the transaction is in a block
    } catch { /* try again */ }
  }
  return null;
}

// ---- main ----------------------------------------------------------------
try {
  const txs = await loadSignedTxs();

  const est = await estimate();
  const missing = est.required_energy - est.available_energy;
  console.log('estimate:', {
    required_energy: est.required_energy,
    available_energy: est.available_energy,
    required_bandwidth: est.required_bandwidth,
    available_bandwidth: est.available_bandwidth,
    active: est.active,
  });
  if (est.available_bandwidth < est.required_bandwidth) {
    console.log('note: not enough bandwidth, the sender burns TRX for the rest. See bandwidth.js to rent it.');
  }

  let order = null;
  if (missing <= 0) {
    console.log('The sender already has enough energy, nothing to buy.');
  } else {
    const volume = Math.min(Math.max(missing, MIN_ENERGY), MAX_ENERGY);
    const quote = await withRetry(() => api('/quote', {
      method: 'POST',
      body: { volume, duration, address: sender, no_activation: true },
    }));
    console.log('quote:', quote);
    if (maxPrice !== null && Number(quote.price_trx) > maxPrice) {
      throw new Error(`Quote ${quote.price_trx} TRX is above MAX_PRICE_TRX, aborting`);
    }
    if (!execute) {
      console.log('Dry run. Add --execute to buy the energy and broadcast.');
      process.exit(0);
    }

    assertNotExpired(txs, timeoutMs + 30000);

    const balance = await withRetry(() => api('/balance?saved=0'));
    if (Number(balance.balance) < Number(quote.price_trx)) {
      throw new Error(`TRX balance ${balance.balance} is below the quote ${quote.price_trx}. Top up first (topup.js).`);
    }

    // 8..128 chars. Persist it with your job so a retry reuses the same key and never pays twice.
    const idempotencyKey = process.env.IDEMPOTENCY_KEY || `transfer-${randomUUID()}`;
    console.log('idempotency_key:', idempotencyKey);
    try {
      order = await withRetry(() => api('/order', {
        method: 'POST',
        body: { address: sender, volume, duration, no_activation: true, idempotency_key: idempotencyKey },
      }));
    } catch (e) {
      if (e.errorCode === 'insufficient_balance') throw new Error('Not enough TRX on the gasrent balance');
      if (e.errorCode === 'inactive_address') throw new Error('The sender is not activated. Activate it first (POST /api/v1/activation).');
      throw e;
    }
    console.log('created:', order);

    // Pending -> Filled | Cancelled. A webhook (order.filled) works too, see webhook-server.js.
    const deadline = Date.now() + timeoutMs;
    let failures = 0;
    while (order.status === 'Pending') {
      if (Date.now() > deadline) {
        throw new Error(`Timed out. Order ${order.order_id} is still Pending, check it later. Nothing was broadcast.`);
      }
      await sleep(3000);
      try {
        order = await api(`/order/${order.order_id}`);
        failures = 0;
      } catch (e) {
        if (!transient(e) || ++failures >= 5) throw e;
      }
      console.log('status:', order.status);
    }
    if (order.status !== 'Filled') {
      console.error('Order', order.status, order, '- nothing was broadcast.');
      process.exit(1);
    }
    console.log('Filled, delegation txid:', order.txid);
  }

  if (!execute) {
    console.log('Dry run. Nothing to buy. Add --execute to broadcast.');
    process.exit(0);
  }

  // Broadcast right after the energy lands.
  assertNotExpired(txs, 5000);
  for (const tx of txs) {
    const txid = await broadcast(tx);
    console.log('broadcast ok:', txid);
    const info = await waitReceipt(txid);
    if (!info) console.log('no receipt yet, check the transaction later');
    else console.log('receipt:', info.receipt?.result || 'SUCCESS', 'energy_usage_total:', info.receipt?.energy_usage_total ?? 0, 'energy_fee:', info.receipt?.energy_fee ?? 0);
  }
} catch (e) {
  console.error(`Error: ${e.message}`);
  process.exit(1);
}
