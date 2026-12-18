export type HeaderMapInput =
  | Headers
  | Record<string, string | string[] | undefined>;

export interface SignPayloadOptions {
  timestamp?: string | number | null;
  deliveryId?: string | null;
}

export interface VerifySignatureOptions {
  secret: string;
  signature: string;
  timestamp?: string | number | null;
  deliveryId?: string | null;
  signatureVersion?: string;
  toleranceSeconds?: number;
  allowLegacyV1?: boolean;
  now?: number | null;
}

export interface ConstructEventOptions {
  payload: string | Buffer | Uint8Array;
  headers: HeaderMapInput;
  secret: string;
  toleranceSeconds?: number;
  allowLegacyV1?: boolean;
  now?: number | null;
}

export interface VerifiedWebhookEvent<TPayload = Record<string, unknown>> {
  event: string;
  deliveryId: string;
  timestamp: string;
  version: 'v1' | 'v2';
  payload: TPayload;
}

export function signPayload(
  rawBody: string | Buffer | Uint8Array,
  secret: string,
  options?: SignPayloadOptions
): string;

export function verifySignature(
  rawBody: string | Buffer | Uint8Array,
  options: VerifySignatureOptions
): { version: 'v1' | 'v2' };

export function constructEvent<TPayload = Record<string, unknown>>(
  options: ConstructEventOptions
): VerifiedWebhookEvent<TPayload>;
