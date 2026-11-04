// Public endpoints, no API key: GET /api/v1/health and GET /api/v1/prices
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
