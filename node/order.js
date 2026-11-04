// POST /api/v1/order with an idempotency key, then poll GET /api/v1/order/{order_id}.
import { randomUUID } from 'node:crypto';
import { api, sleep } from './client.js';

const address = process.env.TRON_ADDRESS;
if (!address) throw new Error('Set TRON_ADDRESS');

// 8..128 chars. Persist it with your job so a retry reuses the same key.
const idempotencyKey = process.env.IDEMPOTENCY_KEY || `order-${randomUUID()}`;

async function createOrder() {
  for (let attempt = 1; ; attempt++) {
    try {
      return await api('/order', {
        method: 'POST',
        body: {
          address,
          volume: 65000,
          duration: '1h',
          no_activation: true,
          idempotency_key: idempotencyKey,
        },
      });
    } catch (e) {
      // 503 unavailable: safe to resend with the same key.
      if (e.status === 503 && attempt < 5) { await sleep(2000 * attempt); continue; }
      throw e;
    }
  }
}

let order = await createOrder();
console.log('created:', order);

const deadline = Date.now() + 10 * 60 * 1000;
while (order.status === 'Pending') {
  if (Date.now() > deadline) throw new Error('Timed out waiting for order');
  await sleep(3000);
  order = await api(`/order/${order.order_id}`);
  console.log('status:', order.status);
}

if (order.status === 'Filled') {
  console.log('Filled, txid:', order.txid, '- now send the USDT transfer.');
} else {
  console.log('Cancelled:', order);
  process.exitCode = 1;
}
