export class GhostBillError extends Error {
  constructor(message, options = undefined) {
    super(message, options);
    this.name = new.target.name;
  }
}

export class GhostBillConnectionError extends GhostBillError {}

export class GhostBillTimeoutError extends GhostBillError {}

export class GhostBillAPIError extends GhostBillError {
  constructor(message, { statusCode = 0, detail = null, payload = null, cause = undefined } = {}) {
    super(message, cause !== undefined ? { cause } : undefined);
    this.statusCode = statusCode;
    this.detail = detail;
    this.payload = payload;
  }
}

export class AuthenticationError extends GhostBillAPIError {}
export class PermissionError extends GhostBillAPIError {}
export class NotFoundError extends GhostBillAPIError {}
export class ConflictError extends GhostBillAPIError {}
export class ValidationError extends GhostBillAPIError {}

export class RateLimitError extends GhostBillAPIError {
  constructor(message, opts = {}) {
    super(message, opts);
    this.retryAfter = opts.retryAfter ?? null;
  }
}

export class ServerError extends GhostBillAPIError {}

export class WebhookVerificationError extends GhostBillError {}
