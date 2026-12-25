import { readFileSync } from 'node:fs';
import {
  AuthenticationError,
  ConflictError,
  GhostBillAPIError,
  GhostBillConnectionError,
  GhostBillTimeoutError,
  NotFoundError,
  PermissionError,
  RateLimitError,
  ServerError,
  ValidationError,
} from './errors.js';

const { version: PKG_VERSION } = JSON.parse(
  readFileSync(new URL('../package.json', import.meta.url), 'utf8'),
);
export const VERSION = PKG_VERSION;

const SAFE_SEGMENT_RE = /^[A-Za-z0-9_-]{1,128}$/;
const IDEMPOTENT_METHODS = new Set(['GET', 'HEAD', 'OPTIONS', 'DELETE']);
const RETRYABLE_STATUSES = new Set([429, 502, 503, 504]);

export function safePathSegment(value, name = 'id') {
  const trimmed = String(value ?? '').trim();
  if (!SAFE_SEGMENT_RE.test(trimmed)) {
    throw new ValidationError(`Invalid ${name} path segment.`);
  }
  return trimmed;
}

function validateBaseUrl(baseUrl) {
  let trimmed = String(baseUrl ?? '').trim();
  let end = trimmed.length;
  while (end > 0 && trimmed.charCodeAt(end - 1) === 47) {
    end -= 1;
  }
  trimmed = trimmed.slice(0, end);
  if (!trimmed) {
    throw new ValidationError('GhostBill baseUrl cannot be empty.');
  }
  let parsed;
  try {
    parsed = new URL(trimmed);
  } catch (err) {
    throw new ValidationError('Invalid GhostBill baseUrl.', { cause: err });
  }
  if (parsed.protocol !== 'http:' && parsed.protocol !== 'https:') {
    throw new ValidationError('GhostBill baseUrl must use http or https.');
  }
  return trimmed;
}

function cleanObject(obj) {
  const out = {};
  for (const [k, v] of Object.entries(obj)) {
    if (v !== undefined && v !== null) {
      out[k] = v;
    }
  }
  return out;
}

function buildQuery(params) {
  if (!params) {
    return '';
  }
  const sp = new URLSearchParams();
  for (const [k, v] of Object.entries(params)) {
    if (v === undefined || v === null || v === '') {
      continue;
    }
    sp.set(k, String(v));
  }
  const qs = sp.toString();
  return qs ? `?${qs}` : '';
}

function parseRetryAfter(headerValue) {
  if (!headerValue) {
    return null;
  }
  const num = Number(headerValue);
  if (Number.isFinite(num) && num >= 0) {
    return num;
  }
  return null;
}

function mapHttpError(statusCode, detail, payload, retryAfter) {
  const msg = detail ? `GhostBill API error (HTTP ${statusCode}): ${detail}` : `GhostBill API error (HTTP ${statusCode})`;
  const opts = { statusCode, detail, payload };
  if (statusCode === 401) return new AuthenticationError(msg, opts);
  if (statusCode === 403) return new PermissionError(msg, opts);
  if (statusCode === 404) return new NotFoundError(msg, opts);
  if (statusCode === 409) return new ConflictError(msg, opts);
  if (statusCode === 400 || statusCode === 422) return new ValidationError(msg, opts);
  if (statusCode === 429) return new RateLimitError(msg, { ...opts, retryAfter });
  if (statusCode >= 500) return new ServerError(msg, opts);
  return new GhostBillAPIError(msg, opts);
}

export class GhostBill {
  constructor({
    apiKey = '',
    baseUrl,
    timeoutMs = 15000,
    maxRetries = 2,
    fetchImpl = globalThis.fetch,
  } = {}) {
    if (typeof fetchImpl !== 'function') {
      throw new GhostBillConnectionError('No fetch implementation available.');
    }
    this.baseUrl = validateBaseUrl(baseUrl);
    this.apiKey = String(apiKey ?? '').trim();
    this.timeoutMs = Math.max(1000, Number(timeoutMs) || 15000);
    this.maxRetries = Math.max(0, Math.min(5, Number(maxRetries) || 0));
    this.fetchImpl = fetchImpl;

    this.health = {
      check: () => this.request('GET', '/health', { auth: false }),
    };

    this.price = {
      get: () => this.request('GET', '/v1/price', { auth: false }),
    };

    this.merchants = {
      register: ({ primaryAddress, viewKey, name = 'My Store', email, webhookUrl } = {}) =>
        this.request('POST', '/v1/merchants', {
          auth: false,
          body: cleanObject({
            primary_address: primaryAddress,
            view_key: viewKey,
            name,
            email,
            webhook_url: webhookUrl,
          }),
        }),
      me: () => this.request('GET', '/v1/merchants/me'),
      update: ({ name, email, webhookUrl } = {}) =>
        this.request('PATCH', '/v1/merchants/me', {
          body: cleanObject({ name, email, webhook_url: webhookUrl }),
        }),
      rotateWebhookSecret: () => this.request('POST', '/v1/merchants/me/webhook-secret'),
    };

    this.apiKeys = {
      create: ({ label, environment = 'live' } = {}) =>
        this.request('POST', '/v1/api-keys', { body: cleanObject({ label, environment }) }),
      list: ({ limit = 50, startingAfter, endingBefore } = {}) =>
        this.request('GET', '/v1/api-keys', {
          query: { limit, starting_after: startingAfter, ending_before: endingBefore },
        }),
      revoke: (keyId) =>
        this.request('DELETE', `/v1/api-keys/${encodeURIComponent(safePathSegment(keyId, 'keyId'))}`),
    };

    this.invoices = {
      create: ({ amountXmr, description, expiresIn, metadata } = {}) =>
        this.request('POST', '/v1/invoices', {
          body: cleanObject({
            amount_xmr: amountXmr !== undefined ? String(amountXmr) : undefined,
            description,
            expires_in: expiresIn,
            metadata,
          }),
        }),
      list: ({ status, limit = 50, startingAfter, endingBefore } = {}) =>
        this.request('GET', '/v1/invoices', {
          query: { status, limit, starting_after: startingAfter, ending_before: endingBefore },
        }),
      get: (invoiceId) =>
        this.request('GET', `/v1/invoices/${encodeURIComponent(safePathSegment(invoiceId, 'invoiceId'))}`),
      getPublic: (invoiceId) =>
        this.request('GET', `/v1/invoices/${encodeURIComponent(safePathSegment(invoiceId, 'invoiceId'))}/public`, {
          auth: false,
        }),
      cancel: (invoiceId) =>
        this.request('POST', `/v1/invoices/${encodeURIComponent(safePathSegment(invoiceId, 'invoiceId'))}/cancel`),
      checkoutUrl: (invoiceId) =>
        `${this.baseUrl}/pay/${encodeURIComponent(safePathSegment(invoiceId, 'invoiceId'))}`,
    };

    this.payments = {
      list: ({ status, invoiceId, limit = 50, startingAfter, endingBefore } = {}) =>
        this.request('GET', '/v1/payments', {
          query: { status, invoice_id: invoiceId, limit, starting_after: startingAfter, ending_before: endingBefore },
        }),
      get: (paymentId) =>
        this.request('GET', `/v1/payments/${encodeURIComponent(safePathSegment(paymentId, 'paymentId'))}`),
    };

    this.customers = {
      create: ({ externalId, email, metadata } = {}) =>
        this.request('POST', '/v1/customers', {
          body: cleanObject({ external_id: externalId, email, metadata }),
        }),
      list: ({ limit = 50, startingAfter, endingBefore } = {}) =>
        this.request('GET', '/v1/customers', {
          query: { limit, starting_after: startingAfter, ending_before: endingBefore },
        }),
      get: (customerId) =>
        this.request('GET', `/v1/customers/${encodeURIComponent(safePathSegment(customerId, 'customerId'))}`),
      update: (customerId, { externalId, email, metadata } = {}) =>
        this.request('PATCH', `/v1/customers/${encodeURIComponent(safePathSegment(customerId, 'customerId'))}`, {
          body: cleanObject({ external_id: externalId, email, metadata }),
        }),
    };

    this.subscriptions = {
      create: ({
        customerId,
        amountXmr,
        intervalDays,
        graceDaysSoft = 3,
        graceDaysHard = 7,
        startAt,
        trialDays,
        metadata,
      } = {}) =>
        this.request('POST', '/v1/subscriptions', {
          body: cleanObject({
            customer_id: customerId,
            amount_xmr: amountXmr !== undefined ? String(amountXmr) : undefined,
            interval_days: intervalDays,
            grace_days_soft: graceDaysSoft,
            grace_days_hard: graceDaysHard,
            start_at: startAt,
            trial_days: trialDays,
            metadata,
          }),
        }),
      list: ({ status, customerId, limit = 50, startingAfter, endingBefore } = {}) =>
        this.request('GET', '/v1/subscriptions', {
          query: { status, customer_id: customerId, limit, starting_after: startingAfter, ending_before: endingBefore },
        }),
      get: (subscriptionId) =>
        this.request('GET', `/v1/subscriptions/${encodeURIComponent(safePathSegment(subscriptionId, 'subscriptionId'))}`),
      update: (subscriptionId, { amountXmr, intervalDays, graceDaysSoft, graceDaysHard, metadata } = {}) =>
        this.request('PATCH', `/v1/subscriptions/${encodeURIComponent(safePathSegment(subscriptionId, 'subscriptionId'))}`, {
          body: cleanObject({
            amount_xmr: amountXmr !== undefined ? String(amountXmr) : undefined,
            interval_days: intervalDays,
            grace_days_soft: graceDaysSoft,
            grace_days_hard: graceDaysHard,
            metadata,
          }),
        }),
      pause: (subscriptionId) =>
        this.request('POST', `/v1/subscriptions/${encodeURIComponent(safePathSegment(subscriptionId, 'subscriptionId'))}/pause`),
      resume: (subscriptionId) =>
        this.request('POST', `/v1/subscriptions/${encodeURIComponent(safePathSegment(subscriptionId, 'subscriptionId'))}/resume`),
      cancel: (subscriptionId) =>
        this.request('POST', `/v1/subscriptions/${encodeURIComponent(safePathSegment(subscriptionId, 'subscriptionId'))}/cancel`),
      prepay: (subscriptionId, periods) =>
        this.request('POST', `/v1/subscriptions/${encodeURIComponent(safePathSegment(subscriptionId, 'subscriptionId'))}/prepay`, {
          body: { periods },
        }),
      renewalLog: (subscriptionId, { limit = 50, startingAfter, endingBefore } = {}) =>
        this.request('GET', `/v1/subscriptions/${encodeURIComponent(safePathSegment(subscriptionId, 'subscriptionId'))}/renewal-log`, {
          query: { limit, starting_after: startingAfter, ending_before: endingBefore },
        }),
    };

    this.webhooks = {
      listDeliveries: ({ invoiceId, status, limit = 50, startingAfter, endingBefore } = {}) =>
        this.request('GET', '/v1/webhooks', {
          query: { invoice_id: invoiceId, status, limit, starting_after: startingAfter, ending_before: endingBefore },
        }),
      get: (deliveryId) =>
        this.request('GET', `/v1/webhooks/${encodeURIComponent(safePathSegment(deliveryId, 'deliveryId'))}`),
      retryDelivery: (deliveryId) =>
        this.request('POST', `/v1/webhooks/${encodeURIComponent(safePathSegment(deliveryId, 'deliveryId'))}/retry`),
      listDeadLetters: ({ resolved, limit = 50, startingAfter, endingBefore } = {}) =>
        this.request('GET', '/v1/webhooks/dead-letters', {
          query: { resolved, limit, starting_after: startingAfter, ending_before: endingBefore },
        }),
      retryDeadLetter: (dlqId) =>
        this.request('POST', `/v1/webhooks/dead-letters/${encodeURIComponent(safePathSegment(dlqId, 'dlqId'))}/retry`),
    };

    this.analytics = {
      revenue: ({ period = '30d' } = {}) =>
        this.request('GET', '/v1/analytics/revenue', { query: { period } }),
      invoices: ({ periodDays = 30 } = {}) =>
        this.request('GET', '/v1/analytics/invoices', { query: { period_days: periodDays } }),
      subscriptions: () =>
        this.request('GET', '/v1/analytics/subscriptions'),
    };
  }

  async request(method, path, { auth = true, query = null, body = undefined } = {}) {
    const upperMethod = String(method).toUpperCase();
    if (auth && !this.apiKey) {
      throw new AuthenticationError('GhostBill apiKey is required for authenticated endpoints.', { statusCode: 401 });
    }

    const url = `${this.baseUrl}${path}${buildQuery(query)}`;
    const headers = {
      Accept: 'application/json',
      'User-Agent': `GhostBill-Node/${VERSION}`,
    };
    if (auth) {
      headers.Authorization = `Bearer ${this.apiKey}`;
    }
    let serializedBody;
    if (body !== undefined) {
      headers['Content-Type'] = 'application/json';
      serializedBody = JSON.stringify(body);
    }

    const canRetryMethod = IDEMPOTENT_METHODS.has(upperMethod);

    for (let attempt = 0; attempt <= this.maxRetries; attempt += 1) {
      const controller = new AbortController();
      const timer = setTimeout(() => controller.abort(), this.timeoutMs);

      let response;
      try {
        response = await this.fetchImpl(url, {
          method: upperMethod,
          headers,
          body: serializedBody,
          redirect: 'manual',
          signal: controller.signal,
        });
      } catch (err) {
        clearTimeout(timer);
        if (err && err.name === 'AbortError') {
          if (canRetryMethod && attempt < this.maxRetries) {
            await sleep(backoffMs(attempt));
            continue;
          }
          throw new GhostBillTimeoutError(`GhostBill request timed out after ${this.timeoutMs}ms`, { cause: err });
        }
        if (canRetryMethod && attempt < this.maxRetries) {
          await sleep(backoffMs(attempt));
          continue;
        }
        throw new GhostBillConnectionError(`GhostBill network request failed: ${err?.message ?? 'unknown error'}`, {
          cause: err,
        });
      } finally {
        clearTimeout(timer);
      }

      if (response.status >= 300 && response.status < 400) {
        throw new GhostBillAPIError(
          `GhostBill returned unexpected redirect (HTTP ${response.status}); redirects are disabled to protect credentials.`,
          { statusCode: response.status }
        );
      }

      const rawText = await response.text();
      let parsed = null;
      if (rawText) {
        try {
          parsed = JSON.parse(rawText);
        } catch {
          parsed = rawText;
        }
      }

      if (response.ok) {
        return parsed;
      }

      const retryAfter = parseRetryAfter(response.headers?.get?.('retry-after'));
      const shouldRetry =
        RETRYABLE_STATUSES.has(response.status) &&
        attempt < this.maxRetries &&
        (response.status === 429 || canRetryMethod);

      if (shouldRetry) {
        const delayMs = retryAfter !== null ? Math.min(5000, retryAfter * 1000) : backoffMs(attempt);
        await sleep(delayMs);
        continue;
      }

      const detail =
        parsed && typeof parsed === 'object' && typeof parsed.detail === 'string'
          ? parsed.detail
          : null;
      throw mapHttpError(response.status, detail, parsed, retryAfter);
    }

    throw new GhostBillConnectionError('GhostBill request failed after exhausting retries.');
  }
}

function backoffMs(attempt) {
  return Math.min(2000, 150 * (2 ** attempt));
}

function sleep(ms) {
  return new Promise((resolve) => setTimeout(resolve, ms));
}
