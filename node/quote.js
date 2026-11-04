// POST /api/v1/quote — price only; does not charge the balance.
import { api } from './client.js';

const quote = await api('/quote', {
  method: 'POST',
  body: {
    volume: 65000,        // 65000..4000000
    duration: '1h',       // 15m | 1h | 1d | 3d
    no_activation: true,  // inactive address -> 400 inactive_address
    ...(process.env.TRON_ADDRESS ? { address: process.env.TRON_ADDRESS } : {}),
  },
});
// { volume, duration, price_trx, price_sun, activation }
console.log(quote);
