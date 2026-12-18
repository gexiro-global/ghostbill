import { describe, it } from 'node:test';
import assert from 'node:assert/strict';
import http from 'node:http';
import { webhooks, WebhookVerificationError } from '../src/index.js';
import { verifySignature, constructEvent } from '../src/webhooks.js';
import { createWebhookRequestListener } from '../../examples/node_webhook_receiver.mjs';

const SECRET = 'whsec_node_test_secret_123';
const NOW = 1797610000;
const TS_ISO = new Date((NOW - 15) * 1000).toISOString();
const DELIVERY_ID = 'bbbb1111-2222-4333-8444-555566667777';
const RAW_BODY = JSON.stringify({ event: 'invoice.paid', invoice: { id: 'inv_node_1', status: 'paid' } });

describe('GhostBill Webhooks & Node Receiver', () => {
  it('verifies valid v2 HMAC-SHA256 signatures with plain object and Fetch Headers', () => {
    const sig = webhooks.signPayload(RAW_BODY, SECRET, { timestamp: TS_ISO, deliveryId: DELIVERY_ID });

    const evPlain = constructEvent({
      payload: Buffer.from(RAW_BODY, 'utf8'),
      headers: {
        'X-GhostBill-Signature': sig.toUpperCase(),
        'X-GhostBill-Signature-Version': 'v2',
        'X-GhostBill-Timestamp': TS_ISO,
        'X-GhostBill-Delivery-Id': DELIVERY_ID,
        'X-GhostBill-Event-Type': 'invoice.paid',
      },
      secret: SECRET,
      now: NOW,
    });
    assert.equal(evPlain.event, 'invoice.paid');
    assert.equal(evPlain.version, 'v2');
    assert.equal(evPlain.deliveryId, DELIVERY_ID);

    const fetchHdrs = new Headers({
      'x-ghostbill-signature': sig,
      'x-ghostbill-signature-version': 'v2',
      'x-ghostbill-timestamp': TS_ISO,
      'x-ghostbill-delivery-id': DELIVERY_ID,
    });
    const evFetch = webhooks.constructEvent({ payload: RAW_BODY, headers: fetchHdrs, secret: SECRET, now: NOW });
    assert.equal(evFetch.payload.invoice.id, 'inv_node_1');
  });

  it('accepts Unix epoch timestamps cleanly', () => {
    const epochTs = String(NOW - 5);
    const sig = webhooks.signPayload(RAW_BODY, SECRET, { timestamp: epochTs, deliveryId: DELIVERY_ID });
    const res = verifySignature(RAW_BODY, {
      secret: SECRET,
      signature: sig,
      timestamp: epochTs,
      deliveryId: DELIVERY_ID,
      signatureVersion: 'v2',
      now: NOW,
    });
    assert.equal(res.version, 'v2');
  });

  it('rejects tampered payloads, malformed signatures, replay skew, missing v2 headers, and mismatches', () => {
    const sig = webhooks.signPayload(RAW_BODY, SECRET, { timestamp: TS_ISO, deliveryId: DELIVERY_ID });

    assert.throws(
      () =>
        constructEvent({
          payload: '{"event":"invoice.paid","invoice":{"id":"inv_tampered"}}',
          headers: {
            'x-ghostbill-signature': sig,
            'x-ghostbill-signature-version': 'v2',
            'x-ghostbill-timestamp': TS_ISO,
            'x-ghostbill-delivery-id': DELIVERY_ID,
          },
          secret: SECRET,
          now: NOW,
        }),
      WebhookVerificationError
    );

    assert.throws(
      () =>
        verifySignature(RAW_BODY, {
          secret: SECRET,
          signature: 'short',
          timestamp: TS_ISO,
          deliveryId: DELIVERY_ID,
          now: NOW,
        }),
      WebhookVerificationError
    );

    const oldTs = new Date((NOW - 600) * 1000).toISOString();
    const oldSig = webhooks.signPayload(RAW_BODY, SECRET, { timestamp: oldTs, deliveryId: DELIVERY_ID });
    assert.throws(
      () =>
        verifySignature(RAW_BODY, {
          secret: SECRET,
          signature: oldSig,
          timestamp: oldTs,
          deliveryId: DELIVERY_ID,
          toleranceSeconds: 300,
          now: NOW,
        }),
      WebhookVerificationError
    );

    const futureTs = new Date((NOW + 600) * 1000).toISOString();
    const futureSig = webhooks.signPayload(RAW_BODY, SECRET, { timestamp: futureTs, deliveryId: DELIVERY_ID });
    assert.throws(
      () =>
        verifySignature(RAW_BODY, {
          secret: SECRET,
          signature: futureSig,
          timestamp: futureTs,
          deliveryId: DELIVERY_ID,
          toleranceSeconds: 300,
          now: NOW,
        }),
      WebhookVerificationError
    );

    assert.throws(
      () =>
        verifySignature(RAW_BODY, {
          secret: SECRET,
          signature: sig,
          now: NOW,
        }),
      WebhookVerificationError
    );

    assert.throws(
      () =>
        constructEvent({
          payload: RAW_BODY,
          headers: {
            'x-ghostbill-signature': sig,
            'x-ghostbill-signature-version': 'v2',
            'x-ghostbill-timestamp': TS_ISO,
            'x-ghostbill-delivery-id': DELIVERY_ID,
            'x-ghostbill-event-type': 'payment.detected',
          },
          secret: SECRET,
          now: NOW,
        }),
      WebhookVerificationError
    );
  });

  it('enforces opt-in gating for legacy v1 signatures', () => {
    const sigV1 = webhooks.signPayload(RAW_BODY, SECRET);
    assert.throws(
      () =>
        constructEvent({
          payload: RAW_BODY,
          headers: { 'x-ghostbill-signature': sigV1, 'x-ghostbill-signature-version': 'v1' },
          secret: SECRET,
          allowLegacyV1: false,
        }),
      WebhookVerificationError
    );

    const ok = constructEvent({
      payload: RAW_BODY,
      headers: { 'x-ghostbill-signature': sigV1, 'x-ghostbill-signature-version': 'v1' },
      secret: SECRET,
      allowLegacyV1: true,
    });
    assert.equal(ok.version, 'v1');
    assert.equal(ok.event, 'invoice.paid');
  });

  it('drives examples/node_webhook_receiver.mjs HTTP server end-to-end with deduplication', async () => {
    const events = [];
    const server = http.createServer(
      createWebhookRequestListener({
        secret: SECRET,
        toleranceSeconds: 0,
        onEvent: (ev) => events.push(ev),
      })
    );
    await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
    const port = server.address().port;
    const url = `http://127.0.0.1:${port}/webhooks/ghostbill`;

    try {
      const badRes = await fetch(url, {
        method: 'POST',
        headers: {
          'content-type': 'application/json',
          'x-ghostbill-signature': '0'.repeat(64),
          'x-ghostbill-signature-version': 'v2',
          'x-ghostbill-timestamp': TS_ISO,
          'x-ghostbill-delivery-id': DELIVERY_ID,
        },
        body: RAW_BODY,
      });
      assert.equal(badRes.status, 400);

      const goodSig = webhooks.signPayload(RAW_BODY, SECRET, { timestamp: TS_ISO, deliveryId: DELIVERY_ID });
      const goodHdrs = {
        'content-type': 'application/json',
        'x-ghostbill-signature': goodSig,
        'x-ghostbill-signature-version': 'v2',
        'x-ghostbill-timestamp': TS_ISO,
        'x-ghostbill-delivery-id': DELIVERY_ID,
        'x-ghostbill-event-type': 'invoice.paid',
      };
      const okRes = await fetch(url, { method: 'POST', headers: goodHdrs, body: RAW_BODY });
      assert.equal(okRes.status, 200);
      assert.deepEqual(await okRes.json(), { status: 'accepted', event: 'invoice.paid' });

      const dupRes = await fetch(url, { method: 'POST', headers: goodHdrs, body: RAW_BODY });
      assert.equal(dupRes.status, 200);
      assert.deepEqual(await dupRes.json(), { status: 'duplicate', event: 'invoice.paid' });
      assert.equal(events.length, 1);
    } finally {
      await new Promise((resolve) => server.close(resolve));
    }
  });
});
