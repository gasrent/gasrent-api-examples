// Top up the gasrent balance with TRX or USDT (TRC20): GET /api/v1/balance, POST /api/v1/topup, GET /api/v1/topup/{id}.
//
// Without --open it only reads: the balances and the top-ups that are still waiting.
// With --open it opens a top-up. That charges nothing by itself. You then send one transfer of the returned
// amount to the returned address within 20 minutes. This script never sends funds.
// Add --wait to poll until the top-up is credited or expires.
//
// Env: GASRENT_KEY, TOPUP_AMOUNT (whole units, minimum 1), TOPUP_CURRENCY (usdt or trx, default usdt), IDEMPOTENCY_KEY.
import { randomUUID } from 'node:crypto';
import { api, sleep } from './client.js';

const balance = await api('/balance?saved=0');
console.log('balances:', balance.balances);

const waiting = await api('/topup'); // unfinished: pending, seen or cooling
console.log('unfinished top-ups:', waiting.length);

if (!process.argv.includes('--open')) {
  console.log('Run with --open (and TOPUP_AMOUNT) to open a top-up.');
  process.exit(0);
}

const amount = Number(process.env.TOPUP_AMOUNT);
if (!Number.isInteger(amount) || amount < 1) throw new Error('Set TOPUP_AMOUNT to a whole number, 1 or more');
const currency = process.env.TOPUP_CURRENCY || 'usdt'; // usdt | trx

// amount_trx is a JSON integer in whole units of `currency`, even for usdt.
// 8..128 chars. Reuse the same key to retry safely after a dropped connection.
const idempotencyKey = process.env.IDEMPOTENCY_KEY || `topup-${randomUUID()}`;
let topup;
try {
  topup = await api('/topup', {
    method: 'POST',
    body: { amount_trx: amount, currency, idempotency_key: idempotencyKey },
  });
} catch (e) {
  if (e.errorCode === 'too_many_topups') throw new Error('5 top-ups are already waiting for a transfer, wait for them to finish');
  throw e;
}
console.log(`Send exactly ${topup.amount_trx} ${topup.currency.toUpperCase()} (TRC20 for usdt) to ${topup.address}`);
console.log('before', topup.expires_at, 'topup_id:', topup.topup_id);

if (process.argv.includes('--wait')) {
  const deadline = Date.parse(topup.expires_at) + 10 * 60 * 1000; // the window, plus the cooling period
  let last = '';
  while (Date.now() < deadline) {
    await sleep(15000);
    let t;
    try {
      t = await api(`/topup/${topup.topup_id}`);
    } catch (e) {
      if (e.status === 429 || e.status === 503 || e.status === undefined) continue;
      throw e;
    }
    // pending -> seen (on the network, waiting for confirmations) -> credited, or cooling -> expired
    if (t.status !== last) console.log('status:', t.status, t.confirmations ?? '');
    last = t.status;
    if (t.status === 'credited') { console.log('Credited, txid:', t.txid); process.exit(0); }
    if (t.status === 'expired') { console.error('Expired, not credited'); process.exit(1); }
  }
  console.error('Gave up waiting, check GET /api/v1/topup/' + topup.topup_id);
  process.exit(1);
}
