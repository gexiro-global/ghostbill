# `@gexiro/ghostbill` (`0.1.2`)

Official zero-dependency Node.js (`>=20`) and TypeScript SDK for **GhostBill** non-custodial Monero (`XMR`) payment processing and recurring billing.

**License:** `Apache-2.0` | **Runtime Dependencies:** `0` (`globalThis.fetch` + `node:crypto`)

---

## Install

```bash
npm install @gexiro/ghostbill
```

Or install directly from the GitHub Release tarball:

```bash
npm install https://github.com/gexiro-global/ghostbill/releases/download/node-sdk-v0.1.2/gexiro-ghostbill-0.1.2.tgz
```

---

## Quick Start

```js
import { GhostBill } from '@gexiro/ghostbill';

const client = new GhostBill({
  apiKey: process.env.GHOSTBILL_API_KEY,
  baseUrl: 'https://your-ghostbill.example',
});

const invoice = await client.invoices.create({
  amountXmr: '0.25',
  description: 'Order #1001',
  expiresIn: 3600,
  metadata: { order_id: '1001' },
});

console.log(invoice.id, invoice.address, client.invoices.checkoutUrl(invoice.id));
```

---

## Webhook Verification (`HMAC-SHA256 v2`)

Verify against raw `Buffer` request bytes before any JSON re-serialization:

```js
import { webhooks, WebhookVerificationError } from '@gexiro/ghostbill';

const event = webhooks.constructEvent({
  payload: rawBodyBuffer,
  headers: req.headers,
  secret: process.env.GHOSTBILL_WEBHOOK_SECRET,
  toleranceSeconds: 300,
});
```

---

## Security Controls

- Enforces `redirect: 'manual'` on all `fetch` calls and throws on HTTP `3xx` so `Authorization: Bearer` tokens never follow redirects.
- Validates every resource ID via `safePathSegment()` (`/^[A-Za-z0-9_-]{1,128}$/`).
- Retries only idempotent methods (`GET`, `HEAD`, `OPTIONS`, `DELETE`) on transient `502`/`503`/`504` or transport failures (`POST` retries on `429` only).
- Constant-time `crypto.timingSafeEqual` verification after fixed-length hex validation, with timestamp replay protection and header/body event consistency check.

---

## Running Tests

```bash
npm --prefix ghostbill-node test
```
