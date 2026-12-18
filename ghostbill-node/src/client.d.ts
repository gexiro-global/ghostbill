export const VERSION: string;

export function safePathSegment(value: string, name?: string): string;

export interface GhostBillClientOptions {
  apiKey?: string;
  baseUrl: string;
  timeoutMs?: number;
  maxRetries?: number;
  fetchImpl?: typeof fetch;
}

export interface CursorPaginationParams {
  limit?: number;
  startingAfter?: string;
  endingBefore?: string;
}

export class GhostBill {
  readonly baseUrl: string;
  readonly apiKey: string;
  readonly timeoutMs: number;
  readonly maxRetries: number;

  constructor(options: GhostBillClientOptions);

  readonly health: {
    check(): Promise<Record<string, unknown>>;
  };

  readonly price: {
    get(): Promise<{
      usd: number | null;
      eur: number | null;
      timestamp: string | null;
      source: string;
      stale: boolean;
    }>;
  };

  readonly merchants: {
    register(params: {
      primaryAddress: string;
      viewKey: string;
      name?: string;
      email?: string;
      webhookUrl?: string;
    }): Promise<Record<string, unknown>>;
    me(): Promise<Record<string, unknown>>;
    update(params: { name?: string; email?: string; webhookUrl?: string }): Promise<Record<string, unknown>>;
    rotateWebhookSecret(): Promise<Record<string, unknown>>;
  };

  readonly apiKeys: {
    create(params?: { label?: string; environment?: 'live' | 'test' }): Promise<Record<string, unknown>>;
    list(params?: CursorPaginationParams): Promise<{ data: Array<Record<string, unknown>>; has_more: boolean }>;
    revoke(keyId: string): Promise<Record<string, unknown>>;
  };

  readonly invoices: {
    create(params: {
      amountXmr: string | number;
      description?: string;
      expiresIn?: number;
      metadata?: Record<string, unknown>;
    }): Promise<Record<string, unknown>>;
    list(params?: CursorPaginationParams & { status?: string }): Promise<{ data: Array<Record<string, unknown>>; has_more: boolean }>;
    get(invoiceId: string): Promise<Record<string, unknown>>;
    getPublic(invoiceId: string): Promise<Record<string, unknown>>;
    cancel(invoiceId: string): Promise<Record<string, unknown>>;
    checkoutUrl(invoiceId: string): string;
  };

  readonly payments: {
    list(params?: CursorPaginationParams & { status?: string; invoiceId?: string }): Promise<{ data: Array<Record<string, unknown>>; has_more: boolean }>;
    get(paymentId: string): Promise<Record<string, unknown>>;
  };

  readonly customers: {
    create(params: { externalId?: string; email?: string; metadata?: Record<string, unknown> }): Promise<Record<string, unknown>>;
    list(params?: CursorPaginationParams): Promise<{ data: Array<Record<string, unknown>>; has_more: boolean }>;
    get(customerId: string): Promise<Record<string, unknown>>;
    update(customerId: string, params: { externalId?: string; email?: string; metadata?: Record<string, unknown> }): Promise<Record<string, unknown>>;
  };

  readonly subscriptions: {
    create(params: {
      customerId: string;
      amountXmr: string | number;
      intervalDays: number;
      graceDaysSoft?: number;
      graceDaysHard?: number;
      startAt?: string;
      trialDays?: number;
      metadata?: Record<string, unknown>;
    }): Promise<Record<string, unknown>>;
    list(params?: CursorPaginationParams & { status?: string; customerId?: string }): Promise<{ data: Array<Record<string, unknown>>; has_more: boolean }>;
    get(subscriptionId: string): Promise<Record<string, unknown>>;
    update(
      subscriptionId: string,
      params: { amountXmr?: string | number; intervalDays?: number; graceDaysSoft?: number; graceDaysHard?: number; metadata?: Record<string, unknown> }
    ): Promise<Record<string, unknown>>;
    pause(subscriptionId: string): Promise<Record<string, unknown>>;
    resume(subscriptionId: string): Promise<Record<string, unknown>>;
    cancel(subscriptionId: string): Promise<Record<string, unknown>>;
    prepay(subscriptionId: string, periods: number): Promise<Record<string, unknown>>;
    renewalLog(subscriptionId: string, params?: CursorPaginationParams): Promise<{ data: Array<Record<string, unknown>>; has_more: boolean }>;
  };

  readonly webhooks: {
    listDeliveries(params?: CursorPaginationParams & { invoiceId?: string; status?: string }): Promise<{ data: Array<Record<string, unknown>>; has_more: boolean }>;
    get(deliveryId: string): Promise<Record<string, unknown>>;
    retryDelivery(deliveryId: string): Promise<Record<string, unknown>>;
    listDeadLetters(params?: CursorPaginationParams & { resolved?: boolean }): Promise<{ data: Array<Record<string, unknown>>; has_more: boolean }>;
    retryDeadLetter(dlqId: string): Promise<Record<string, unknown>>;
  };

  readonly analytics: {
    revenue(params?: { period?: string }): Promise<Record<string, unknown>>;
    invoices(params?: { periodDays?: number }): Promise<Record<string, unknown>>;
    subscriptions(): Promise<Record<string, unknown>>;
  };

  request<T = unknown>(
    method: string,
    path: string,
    options?: { auth?: boolean; query?: Record<string, unknown> | null; body?: unknown }
  ): Promise<T>;
}
