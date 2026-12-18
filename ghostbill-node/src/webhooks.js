import { createHmac, timingSafeEqual } from 'node:crypto';
import { WebhookVerificationError } from './errors.js';

const HEX_64_RE = /^[0-9a-f]{64}$/;
const EPOCH_RE = /^\d+$/;

function toBuffer(rawBody) {
  if (Buffer.isBuffer(rawBody)) {
    return rawBody;
  }
  if (rawBody instanceof Uint8Array) {
    return Buffer.from(rawBody.buffer, rawBody.byteOffset, rawBody.byteLength);
  }
  if (typeof rawBody === 'string') {
    return Buffer.from(rawBody, 'utf8');
  }
  throw new WebhookVerificationError('Webhook payload must be a string, Buffer, or Uint8Array.');
}

export function normalizeHeaders(headers) {
  const out = new Map();
  if (!headers) {
    return out;
  }
  if (typeof headers.forEach === 'function' && typeof headers.get === 'function') {
    headers.forEach((value, key) => {
      out.set(String(key).toLowerCase().trim(), String(value));
    });
    return out;
  }
  if (typeof headers === 'object') {
    for (const [key, value] of Object.entries(headers)) {
      if (value === undefined || value === null) {
        continue;
      }
      const normalized = Array.isArray(value) ? String(value[0] ?? '') : String(value);
      out.set(String(key).toLowerCase().trim(), normalized);
    }
  }
  return out;
}

function parseTimestampSeconds(timestamp) {
  const trimmed = String(timestamp).trim();
  if (!trimmed) {
    throw new WebhookVerificationError('Missing X-GhostBill-Timestamp header.');
  }
  if (EPOCH_RE.test(trimmed)) {
    return Number.parseInt(trimmed, 10);
  }
  const parsedMs = Date.parse(trimmed);
  if (Number.isNaN(parsedMs)) {
    throw new WebhookVerificationError('Invalid X-GhostBill-Timestamp format.');
  }
  return Math.floor(parsedMs / 1000);
}

export function signPayload(rawBody, secret, { timestamp = null, deliveryId = null } = {}) {
  if (typeof secret !== 'string' || secret.length === 0) {
    throw new WebhookVerificationError('Webhook signing secret must be a non-empty string.');
  }
  const bodyBytes = toBuffer(rawBody);
  const hmac = createHmac('sha256', Buffer.from(secret, 'utf8'));
  if (timestamp !== null && timestamp !== undefined && deliveryId !== null && deliveryId !== undefined) {
    hmac.update(Buffer.from(`${String(timestamp)}.${String(deliveryId)}.`, 'utf8'));
  }
  hmac.update(bodyBytes);
  return hmac.digest('hex').toLowerCase();
}

export function verifySignature(
  rawBody,
  {
    secret,
    signature,
    timestamp = null,
    deliveryId = null,
    signatureVersion = '',
    toleranceSeconds = 300,
    allowLegacyV1 = false,
    now = null,
  } = {}
) {
  if (typeof secret !== 'string' || secret.length === 0) {
    throw new WebhookVerificationError('Webhook secret is not configured.');
  }
  const bodyBytes = toBuffer(rawBody);
  if (bodyBytes.length === 0) {
    throw new WebhookVerificationError('Webhook payload cannot be empty.');
  }

  const normalizedSig = String(signature ?? '').trim().toLowerCase();
  if (!HEX_64_RE.test(normalizedSig)) {
    throw new WebhookVerificationError('Missing or malformed X-GhostBill-Signature header.');
  }

  const version = String(signatureVersion ?? '').trim().toLowerCase();
  if (version === 'v1') {
    if (!allowLegacyV1) {
      throw new WebhookVerificationError('Legacy v1 webhook signatures are disabled.');
    }
    const expected = signPayload(bodyBytes, secret);
    const a = Buffer.from(expected, 'utf8');
    const b = Buffer.from(normalizedSig, 'utf8');
    if (a.length !== b.length || !timingSafeEqual(a, b)) {
      throw new WebhookVerificationError('Invalid v1 webhook signature.');
    }
    return { version: 'v1' };
  }

  if (version !== '' && version !== 'v2') {
    throw new WebhookVerificationError('Unsupported webhook signature version.');
  }

  const tsStr = String(timestamp ?? '').trim();
  const didStr = String(deliveryId ?? '').trim();
  if (!tsStr || !didStr) {
    throw new WebhookVerificationError('Missing required v2 webhook timestamp or delivery ID header.');
  }

  const tsSeconds = parseTimestampSeconds(tsStr);
  const tol = Number(toleranceSeconds);
  if (Number.isFinite(tol) && tol > 0) {
    const currentSeconds = now !== null && now !== undefined ? Number(now) : Math.floor(Date.now() / 1000);
    if (Math.abs(currentSeconds - tsSeconds) > tol) {
      throw new WebhookVerificationError('Webhook timestamp outside allowed replay tolerance window.');
    }
  }

  const expected = signPayload(bodyBytes, secret, { timestamp: tsStr, deliveryId: didStr });
  const a = Buffer.from(expected, 'utf8');
  const b = Buffer.from(normalizedSig, 'utf8');
  if (a.length !== b.length || !timingSafeEqual(a, b)) {
    throw new WebhookVerificationError('Invalid v2 webhook signature.');
  }

  return { version: 'v2' };
}

export function constructEvent({
  payload,
  headers,
  secret,
  toleranceSeconds = 300,
  allowLegacyV1 = false,
  now = null,
} = {}) {
  const bodyBytes = toBuffer(payload);
  const hdrs = normalizeHeaders(headers);

  const signature = hdrs.get('x-ghostbill-signature') ?? '';
  const signatureVersion = hdrs.get('x-ghostbill-signature-version') ?? '';
  const timestamp = hdrs.get('x-ghostbill-timestamp') ?? '';
  const deliveryId = hdrs.get('x-ghostbill-delivery-id') ?? hdrs.get('x-ghostbill-event-id') ?? '';
  const headerEvent = (hdrs.get('x-ghostbill-event-type') ?? '').trim();

  const { version } = verifySignature(bodyBytes, {
    secret,
    signature,
    timestamp,
    deliveryId,
    signatureVersion,
    toleranceSeconds,
    allowLegacyV1,
    now,
  });

  let parsed;
  try {
    parsed = JSON.parse(bodyBytes.toString('utf8'));
  } catch (err) {
    throw new WebhookVerificationError('Invalid JSON webhook payload.', { cause: err });
  }

  if (parsed === null || typeof parsed !== 'object' || Array.isArray(parsed)) {
    throw new WebhookVerificationError('Webhook JSON payload must be an object.');
  }

  const payloadEvent = typeof parsed.event === 'string' ? parsed.event.trim() : '';
  if (headerEvent && payloadEvent && headerEvent !== payloadEvent) {
    throw new WebhookVerificationError('Webhook header event type does not match JSON payload event.');
  }

  const event = headerEvent || payloadEvent;
  if (!event) {
    throw new WebhookVerificationError('Missing webhook event type.');
  }

  return {
    event,
    deliveryId,
    timestamp,
    version,
    payload: parsed,
  };
}
