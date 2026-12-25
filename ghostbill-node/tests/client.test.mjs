import { readFileSync } from 'node:fs';
import { describe, it } from 'node:test';
import assert from 'node:assert/strict';
import {
  AuthenticationError,
  ConflictError,
  GhostBill,
  GhostBillAPIError,
  GhostBillConnectionError,
  GhostBillTimeoutError,
  NotFoundError,
  RateLimitError,
  ServerError,
  ValidationError,
  VERSION,
  safePathSegment,
} from '../src/index.js';

function jsonResponse(data, status = 200, headers = {}) {
  return new Response(JSON.stringify(data), {
    status,
    headers: { 'content-type': 'application/json', ...headers },
  });
}

describe('GhostBill Client', () => {
  it('exposes SDK version and validates baseUrl schemes', () => {
    const pkg = JSON.parse(
      readFileSync(new URL('../package.json', import.meta.url), 'utf8'),
    );
    assert.match(VERSION, /^\d+\.\d+\.\d+(?:[-.][0-9A-Za-z.]+)?$/);
    assert.equal(VERSION, pkg.version);
    assert.throws(() => new GhostBill({ baseUrl: '' }), ValidationError);
    assert.throws(() => new GhostBill({ baseUrl: 'ftp://ghostbill.example' }), ValidationError);
    const client = new GhostBill({ baseUrl: 'https://pay.example.org///' });
    assert.equal(client.baseUrl, 'https://pay.example.org');
    const t0 = performance.now();
    assert.throws(() => new GhostBill({ baseUrl: `${'/'.repeat(50000)}a` }), ValidationError);
    assert.ok(performance.now() - t0 < 50);
  });

  it('validates safePathSegment against path traversal and special chars', () => {
    assert.equal(safePathSegment('inv_123-abc'), 'inv_123-abc');
    for (const bad of ['', '../secret', 'inv/123', 'inv?x=1', 'a b', 'a\nb']) {
      assert.throws(() => safePathSegment(bad, 'invoiceId'), ValidationError);
    }
  });

  it('calls public health, price, and public invoice endpoints without auth', async () => {
    const calls = [];
    const client = new GhostBill({
      baseUrl: 'http://ghostbill.internal',
      fetchImpl: async (url, init) => {
        calls.push({ url, init });
        if (url.endsWith('/health')) return jsonResponse({ status: 'healthy', blocks_behind: 0 });
        if (url.endsWith('/v1/price')) return jsonResponse({ usd: 350.5, eur: 325.0, stale: false });
        if (url.endsWith('/v1/invoices/inv_1/public')) return jsonResponse({ id: 'inv_1', status: 'pending' });
        return jsonResponse({}, 404);
      },
    });

    const health = await client.health.check();
    const price = await client.price.get();
    const pub = await client.invoices.getPublic('inv_1');

    assert.equal(health.status, 'healthy');
    assert.equal(price.usd, 350.5);
    assert.equal(pub.id, 'inv_1');
    assert.equal(client.invoices.checkoutUrl('inv_1'), 'http://ghostbill.internal/pay/inv_1');
    for (const c of calls) {
      assert.equal(c.init.redirect, 'manual');
      assert.equal(c.init.headers.Authorization, undefined);
    }
  });

  it('fails early when apiKey is missing on authenticated routes', async () => {
    const client = new GhostBill({ baseUrl: 'https://pay.example.org', fetchImpl: async () => jsonResponse({}) });
    await assert.rejects(() => client.merchants.me(), AuthenticationError);
  });

  it('covers all 9 authenticated resource namespaces and cursor params', async () => {
    const seen = [];
    const client = new GhostBill({
      apiKey: 'gb_test_token',
      baseUrl: 'https://pay.example.org',
      fetchImpl: async (url, init) => {
        seen.push({ url, method: init.method, body: init.body ? JSON.parse(init.body) : null, auth: init.headers.Authorization });
        return jsonResponse({ data: [], has_more: false, id: 'res_1' }, 200);
      },
    });

    await client.merchants.register({ primaryAddress: '4' + '1'.repeat(94), viewKey: 'a'.repeat(64), name: 'Store' });
    await client.merchants.me();
    await client.merchants.update({ webhookUrl: 'https://hook.example' });
    await client.merchants.rotateWebhookSecret();
    await client.apiKeys.create({ label: 'ci', environment: 'test' });
    await client.apiKeys.list({ limit: 10, startingAfter: 'k_1' });
    await client.apiKeys.revoke('k_1');
    await client.invoices.create({ amountXmr: '0.25', description: 'Order #1', expiresIn: 1800, metadata: { source: 'node' } });
    await client.invoices.list({ status: 'pending', limit: 25 });
    await client.invoices.get('inv_1');
    await client.invoices.cancel('inv_1');
    await client.payments.list({ invoiceId: 'inv_1' });
    await client.payments.get('pay_1');
    await client.customers.create({ externalId: 'cust_ext', email: 'a@example.com' });
    await client.customers.list();
    await client.customers.get('cust_1');
    await client.customers.update('cust_1', { email: 'b@example.com' });
    await client.subscriptions.create({ customerId: 'cust_1', amountXmr: '0.05', intervalDays: 30, trialDays: 7 });
    await client.subscriptions.list({ status: 'active', customerId: 'cust_1' });
    await client.subscriptions.get('sub_1');
    await client.subscriptions.update('sub_1', { amountXmr: '0.06' });
    await client.subscriptions.pause('sub_1');
    await client.subscriptions.resume('sub_1');
    await client.subscriptions.prepay('sub_1', 3);
    await client.subscriptions.renewalLog('sub_1', { limit: 5 });
    await client.subscriptions.cancel('sub_1');
    await client.webhooks.listDeliveries({ status: 'failed' });
    await client.webhooks.get('del_1');
    await client.webhooks.retryDelivery('del_1');
    await client.webhooks.listDeadLetters({ resolved: false });
    await client.webhooks.retryDeadLetter('dlq_1');
    await client.analytics.revenue({ period: '7d' });
    await client.analytics.invoices({ periodDays: 14 });
    await client.analytics.subscriptions();

    assert.equal(seen.length, 34);
    assert.equal(seen[0].auth, undefined);
    assert.equal(seen[1].auth, 'Bearer gb_test_token');
    assert.ok(seen[7].body.amount_xmr === '0.25' && seen[7].body.expires_in === 1800);
    assert.ok(seen[31].url.endsWith('/v1/analytics/revenue?period=7d'));
    assert.ok(seen[32].url.endsWith('/v1/analytics/invoices?period_days=14'));
  });

  it('blocks HTTP 3xx redirects to protect credentials', async () => {
    const client = new GhostBill({
      apiKey: 'gb_live_token',
      baseUrl: 'https://pay.example.org',
      fetchImpl: async () => new Response('', { status: 302, headers: { location: 'https://evil.example' } }),
    });
    await assert.rejects(() => client.invoices.get('inv_1'), GhostBillAPIError);
  });

  it('maps HTTP status codes to typed errors and honors idempotent retry rules', async () => {
    let attempts = 0;
    const retryGet = new GhostBill({
      apiKey: 'gb_test_token',
      baseUrl: 'https://pay.example.org',
      maxRetries: 2,
      fetchImpl: async () => {
        attempts += 1;
        if (attempts < 2) {
          return jsonResponse({ detail: 'upstream busy' }, 503);
        }
        return jsonResponse({ id: 'inv_ok' }, 200);
      },
    });
    const inv = await retryGet.invoices.get('inv_ok');
    assert.equal(inv.id, 'inv_ok');
    assert.equal(attempts, 2);

    let postAttempts = 0;
    const noRetryPost = new GhostBill({
      apiKey: 'gb_test_token',
      baseUrl: 'https://pay.example.org',
      maxRetries: 2,
      fetchImpl: async () => {
        postAttempts += 1;
        return jsonResponse({ detail: 'db error' }, 503);
      },
    });
    await assert.rejects(() => noRetryPost.invoices.create({ amountXmr: '0.1' }), ServerError);
    assert.equal(postAttempts, 1);

    let rlAttempts = 0;
    const rlClient = new GhostBill({
      apiKey: 'gb_test_token',
      baseUrl: 'https://pay.example.org',
      maxRetries: 1,
      fetchImpl: async () => {
        rlAttempts += 1;
        return jsonResponse({ detail: 'slow down' }, 429, { 'retry-after': '0' });
      },
    });
    await assert.rejects(
      () => rlClient.invoices.list(),
      (err) => err instanceof RateLimitError && err.retryAfter === 0
    );
    assert.equal(rlAttempts, 2);

    for (const [status, Err] of [
      [401, AuthenticationError],
      [404, NotFoundError],
      [409, ConflictError],
      [422, ValidationError],
    ]) {
      const c = new GhostBill({
        apiKey: 'gb_test_token',
        baseUrl: 'https://pay.example.org',
        maxRetries: 0,
        fetchImpl: async () => jsonResponse({ detail: 'err' }, status),
      });
      await assert.rejects(() => c.merchants.me(), Err);
    }
  });

  it('throws GhostBillTimeoutError on AbortError and GhostBillConnectionError on network error', async () => {
    const timeoutClient = new GhostBill({
      apiKey: 'gb_test_token',
      baseUrl: 'https://pay.example.org',
      maxRetries: 0,
      fetchImpl: async () => {
        const e = new Error('aborted');
        e.name = 'AbortError';
        throw e;
      },
    });
    await assert.rejects(() => timeoutClient.merchants.me(), GhostBillTimeoutError);

    const netClient = new GhostBill({
      apiKey: 'gb_test_token',
      baseUrl: 'https://pay.example.org',
      maxRetries: 0,
      fetchImpl: async () => {
        throw new TypeError('connect ECONNREFUSED');
      },
    });
    await assert.rejects(() => netClient.merchants.me(), GhostBillConnectionError);
  });
});
