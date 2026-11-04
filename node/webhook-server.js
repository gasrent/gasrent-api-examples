// Receives gasrent webhooks. X-Signature = hex HMAC-SHA256 of the raw body, keyed with your secret.
import express from 'express';
import { createHmac, timingSafeEqual } from 'node:crypto';

const SECRET = process.env.GASRENT_WEBHOOK_SECRET;
if (!SECRET || SECRET.length < 16) throw new Error('Set GASRENT_WEBHOOK_SECRET (>= 16 chars)');

const app = express();

app.post('/gasrent/webhook', express.raw({ type: 'application/json' }), (req, res) => {
  const raw = Buffer.isBuffer(req.body) ? req.body : Buffer.alloc(0);
  const expected = Buffer.from(createHmac('sha256', SECRET).update(raw).digest('hex'));
  const got = Buffer.from(String(req.get('X-Signature') || ''));
  if (got.length !== expected.length || !timingSafeEqual(got, expected)) {
    return res.status(401).end();
  }

  const evt = JSON.parse(raw.toString('utf8'));
  // Deliveries are retried on non-2xx, so keep this handler idempotent.
  switch (evt.event) {
    case 'order.filled':
      // Look up your job by evt.idempotency_key or evt.order_id, then send USDT.
      console.log('energy filled', evt.order_id, evt.idempotency_key, evt.txid);
      break;
    case 'order.cancelled':
      console.log('energy cancelled', evt.order_id);
      break;
    case 'bandwidth.filled':
    case 'bandwidth.cancelled':
      console.log(evt.event, evt.order_id, evt.volume, evt.duration);
      break;
    default:
      console.log('event', evt.event);
  }
  res.status(200).end();
});

const port = Number(process.env.PORT || 3000);
app.listen(port, () => console.log(`listening on :${port}/gasrent/webhook`));
