/**
 * Zero-dependency GhostBill HMAC-SHA256 v2 webhook receiver for Node.js 20+.
 *
 * Usage:
 *   export GHOSTBILL_WEBHOOK_SECRET="whsec_..."
 *   node examples/node_webhook_receiver.mjs
 */

import http from 'node:http';
import { pathToFileURL } from 'node:url';
import { webhooks, WebhookVerificationError } from '../ghostbill-node/src/index.js';

export function createWebhookRequestListener({
  secret,
  toleranceSeconds = 300,
  seenDeliveries = new Set(),
  onEvent = () => {},
} = {}) {
  return (req, res) => {
    if (req.method !== 'POST' || (req.url !== '/webhooks/ghostbill' && req.url !== '/')) {
      res.writeHead(404, { 'Content-Type': 'application/json' });
      res.end(JSON.stringify({ error: 'Not Found' }));
      return;
    }

    const chunks = [];
    let totalBytes = 0;
    const maxBytes = 1024 * 1024;
    let aborted = false;

    req.on('data', (chunk) => {
      totalBytes += chunk.length;
      if (totalBytes > maxBytes) {
        aborted = true;
        res.writeHead(413, { 'Content-Type': 'application/json' });
        res.end(JSON.stringify({ error: 'Payload too large' }));
        req.destroy();
        return;
      }
      chunks.push(chunk);
    });

    req.on('end', () => {
      if (aborted) {
        return;
      }
      const rawBody = Buffer.concat(chunks);
      let verified;
      try {
        verified = webhooks.constructEvent({
          payload: rawBody,
          headers: req.headers,
          secret,
          toleranceSeconds,
        });
      } catch (err) {
        const statusCode = err instanceof WebhookVerificationError ? 400 : 500;
        res.writeHead(statusCode, { 'Content-Type': 'application/json' });
        res.end(JSON.stringify({ error: err.message }));
        return;
      }

      if (verified.deliveryId && seenDeliveries.has(verified.deliveryId)) {
        res.writeHead(200, { 'Content-Type': 'application/json' });
        res.end(JSON.stringify({ status: 'duplicate', event: verified.event }));
        return;
      }

      if (verified.deliveryId) {
        seenDeliveries.add(verified.deliveryId);
        if (seenDeliveries.size > 10000) {
          const oldest = seenDeliveries.values().next().value;
          seenDeliveries.delete(oldest);
        }
      }

      onEvent(verified);

      res.writeHead(200, { 'Content-Type': 'application/json' });
      res.end(JSON.stringify({ status: 'accepted', event: verified.event }));
    });
  };
}

const isEntrypoint =
  typeof process.argv[1] === 'string' &&
  import.meta.url === pathToFileURL(process.argv[1]).href;

if (isEntrypoint) {
  const secret = process.env.GHOSTBILL_WEBHOOK_SECRET ?? '';
  if (!secret) {
    console.error('GHOSTBILL_WEBHOOK_SECRET environment variable is required.');
    process.exit(1);
  }
  const host = process.env.HOST ?? '127.0.0.1';
  const port = Number.parseInt(process.env.PORT ?? '8081', 10);
  const server = http.createServer(
    createWebhookRequestListener({
      secret,
      onEvent: (verified) => {
        console.log(
          JSON.stringify({
            received: verified.event,
            deliveryId: verified.deliveryId,
            invoiceId: verified.payload?.invoice?.id ?? null,
          })
        );
      },
    })
  );
  server.listen(port, host, () => {
    console.log(`Listening on http://${host}:${port}/webhooks/ghostbill`);
  });
}
