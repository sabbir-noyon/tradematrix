type Failure = { code?: unknown; message?: unknown; data?: { status?: unknown }; status?: unknown };

export class RequestError extends Error {
  readonly status: number | null;
  readonly code: string;
  readonly uncertain: boolean;

  constructor(message: string, status: number | null, code: string) {
    super(message);
    this.name = 'TradeMatrixRequestError';
    this.status = status;
    this.code = code;
    this.uncertain = status === null || status >= 500 || code === 'tradematrix_outcome_unknown';
  }
}

export function normalizeFailure(error: unknown, fallback: string): RequestError {
  if (error instanceof RequestError) return error;
  if (typeof error !== 'object' || error === null) return new RequestError(fallback, null, '');
  const failure = error as Failure;
  const value = failure.data?.status ?? failure.status;
  const status = typeof value === 'number' && Number.isInteger(value) && value >= 400 && value <= 599 ? value : null;
  const code = typeof failure.code === 'string' ? failure.code : '';
  const message = typeof failure.message === 'string' && code && status && status < 500 ? failure.message : fallback;
  return new RequestError(message, status, code);
}

export function operationId(): string {
  const bytes = crypto.getRandomValues(new Uint8Array(16));
  bytes[6] = (bytes[6] & 15) | 64;
  bytes[8] = (bytes[8] & 63) | 128;
  const value = Array.from(bytes, b => b.toString(16).padStart(2, '0')).join('');
  return [value.slice(0,8), value.slice(8,12), value.slice(12,16), value.slice(16,20), value.slice(20)].join('-');
}
