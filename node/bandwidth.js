// Bandwidth: POST /api/v1/bandwidth/quote, POST /api/v1/bandwidth, GET /api/v1/bandwidth/{order_id}.
// Same key and TRX balance as energy, but separate orders. The address is never activated.
import { randomUUID } from 'node:crypto';
import { api, sleep } from './client.js';

const address = process.env.TRON_ADDRESS;
const req = { volume: 1000, duration: '1h' }; // volume 1..100000; duration 5m | 1h | 1d | 3d | 7d

const quote = await api('/bandwidth/quote', {
  method: 'POST',
  body: { ...req, ...(address ? { address } : {}) },
});
console.log('quote:', quote); // { resource, volume, duration, price_trx, price_sun }

if (process.argv.includes('--order')) {
  if (!address) throw new Error('Set TRON_ADDRESS');
  let order = await api('/bandwidth', {
    method: 'POST',
    body: { ...req, address, idempotency_key: `bandwidth-${randomUUID()}` },
  });
  console.log('created:', order);
  while (order.status === 'Pending') {
    await sleep(3000);
    order = await api(`/bandwidth/${order.order_id}`);
    console.log('status:', order.status);
  }
  console.log('final:', order);
} else {
  console.log('Run with --order to place the bandwidth order.');
}
