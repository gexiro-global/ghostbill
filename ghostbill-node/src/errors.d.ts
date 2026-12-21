export class GhostBillError extends Error {
  constructor(message: string, options?: ErrorOptions);
}

export class GhostBillConnectionError extends GhostBillError {}

export class GhostBillTimeoutError extends GhostBillError {}

export interface GhostBillAPIErrorOptions extends ErrorOptions {
  statusCode?: number;
  detail?: string | null;
  payload?: unknown;
}

export class GhostBillAPIError extends GhostBillError {
  readonly statusCode: number;
  readonly detail: string | null;
  readonly payload: unknown;
  constructor(message: string, options?: GhostBillAPIErrorOptions);
}

export class AuthenticationError extends GhostBillAPIError {}
export class PermissionError extends GhostBillAPIError {}
export class NotFoundError extends GhostBillAPIError {}
export class ConflictError extends GhostBillAPIError {}
export class ValidationError extends GhostBillAPIError {}

export class RateLimitError extends GhostBillAPIError {
  readonly retryAfter: number | null;
  constructor(message: string, options?: GhostBillAPIErrorOptions & { retryAfter?: number | null });
}

export class ServerError extends GhostBillAPIError {}

export class WebhookVerificationError extends GhostBillError {}
