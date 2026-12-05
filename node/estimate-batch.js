// One sender, 1 to 20 recipients: POST /api/v1/energy with to_addresses, then price the missing energy.
// Read only: nothing is bought. The service adds up the energy of every transfer, so one order covers the batch.
// An address may repeat, each repeat is one more transfer. A recipient that holds no USDT costs more on its first transfer.
//
// Env: GASRENT_KEY, SENDER_ADDRESS, RECIPIENT_ADDRESSES (comma separated), optional PREPARE=1 (sender not active
// or without USDT yet), DURATION (default 1h).
import { api } from './client.js';

const sender = process.env.SENDER_ADDRESS;
const recipients = (process.env.RECIPIENT_ADDRESSES || '').split(',').map((s) => s.trim()).filter(Boolean);
if (!sender || recipients.length === 0) throw new Error('Set SENDER_ADDRESS and RECIPIENT_ADDRESSES');
if (recipients.length > 20) throw new Error('At most 20 recipients per call (400 too_many_addresses)');

const est = await api('/energy', {
  method: 'POST',
  body: {
    from_address: sender,
    to_addresses: recipients,
    ...(process.env.PREPARE === '1' ? { prepare: true } : {}),
  },
});
console.table(est.transfers);
const missing = est.required_energy - est.available_energy;
console.log({
  required_energy: est.required_energy,
  available_energy: est.available_energy,
  missing,
  required_bandwidth: est.required_bandwidth,
  available_bandwidth: est.available_bandwidth,
});

if (missing <= 0) {
  console.log('The sender already has enough energy.');
} else {
  const quote = await api('/quote', {
    method: 'POST',
    body: { volume: Math.max(missing, 30000), duration: process.env.DURATION || '1h', address: sender, no_activation: true },
  });
  console.log('quote for the missing energy:', quote);
}
