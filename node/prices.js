// Public endpoints, no API key: GET /api/v1/health and GET /api/v1/prices
// Note: GET /api/v1/prices is public but not yet in https://gasrent.click/api.html — fields may change; the quote endpoint is the authoritative price. bandwidth.min_volume is the smallest currently available supplier package; the documented bandwidth order range is 1-100000.
import { api } from './client.js';

const health = await api('/health', { auth: false });
console.log('health:', health);

const prices = await api('/prices', { auth: false });
console.log('updated_at:', prices.updated_at, 'currency:', prices.currency);
for (const resource of ['energy', 'bandwidth']) {
  const r = prices[resource];
  if (!r) continue;
  console.log(`\n${resource} (volume ${r.min_volume}..${r.max_volume})`);
  console.table(r.tiers);
}
