/**
 * Error taxonomy, ported from the Python SDK.
 *
 * Python uses multiple inheritance (an ambiguous 503 on a mutation is both
 * "unavailable" and "ambiguous"). TypeScript classes have one parent, so the
 * cross-cutting facts are flags on every error:
 *
 *   ambiguous   the original mutation may have been applied: look it up with
 *               the same idempotency key, never resend under a new one
 *   retryable   safe to retry with the same key and byte-identical body
 *               (after `retryAfter` when present)
 *
 * Always branch on the flags, not only on `instanceof`.
 */

export interface ResponseMetadata {
  httpStatus: number
  requestId: string | null
  environment: string | null
  retryAfter: string | null
}

export interface TaxIDErrorOptions {
  code?: string | null
  resultCd?: string | null
  ambiguous?: boolean
  retryable?: boolean
  idempotencyKey?: string | null
  body?: unknown
  cause?: unknown
}

export class TaxIDError extends Error {
  override name = 'TaxIDError'
  code: string | null
  /** KRA `resultCd` for application errors inside a 200 body. */
  resultCd: string | null
  ambiguous: boolean
  retryable: boolean
  idempotencyKey: string | null
  httpStatus: number | null = null
  requestId: string | null = null
  environment: string | null = null
  retryAfter: string | null = null
  responseMetadata: ResponseMetadata | null = null
  /** Parsed error body, when there was one. */
  body: unknown

  constructor(message: string, options: TaxIDErrorOptions = {}) {
    super(message, options.cause !== undefined ? { cause: options.cause } : undefined)
    this.code = options.code ?? null
    this.resultCd = options.resultCd ?? null
    this.ambiguous = options.ambiguous ?? false
    this.retryable = options.retryable ?? false
    this.idempotencyKey = options.idempotencyKey ?? null
    this.body = options.body
  }

  /** A failed mutation that must be reconciled against the original before any replay. */
  requiresReconciliation = false
  /** Control-unit error code from a VSCU problem-details body (`vscu_code`). */
  vscuCode: string | null = null
}

/** 401 — missing or inactive credential. */
export class AuthenticationError extends TaxIDError { override name = 'AuthenticationError' }
/** 403 — scope or permission denied. */
export class AuthorizationError extends TaxIDError { override name = 'AuthorizationError' }
/** 403 `WORKER_DEFERRED` — refused before dispatch; retry with the same key and body. */
export class WorkerDeferredError extends AuthorizationError { override name = 'WorkerDeferredError' }

/** 404. `taxidNotFound` is true only when TaxID's own error body says NOT_FOUND. */
export class NotFoundError extends TaxIDError {
  override name = 'NotFoundError'
  taxidNotFound = false
}

/** 429 — honour `retryAfter`. Not retried automatically. */
export class RateLimitError extends TaxIDError { override name = 'RateLimitError' }

/** Service unavailable on a read, or a request that provably never left the client. */
export class ServiceUnavailableError extends TaxIDError { override name = 'ServiceUnavailableError' }
/** 503 `WORKER_STOPPING` — refused before dispatch; retryable. */
export class WorkerStoppingError extends ServiceUnavailableError { override name = 'WorkerStoppingError' }
/**
 * 503 `SALES_NOT_ACCEPTED` — this process takes no sales; nothing was stored or sent.
 * Not ambiguous. Retrying the same URL will not help: point baseUrl at the API origin.
 */
export class SalesNotAcceptedError extends ServiceUnavailableError { override name = 'SalesNotAcceptedError' }
/** 503 `KRA_CONNECTIVITY_TIMEOUT` — the 24-hour VSCU offline ceiling was reached. */
export class KRAConnectivityTimeoutError extends TaxIDError { override name = 'KRAConnectivityTimeoutError' }
/** 503 with `oscu_code` — transient OSCU failure. Ambiguous on a mutation. */
export class OSCUUnavailableError extends TaxIDError {
  override name = 'OSCUUnavailableError'
  oscuCode: string | null = null
}

/**
 * The outcome of a mutation is unknown: timeout after sending, 500/502/504,
 * 503 on a mutation, or an unusable 2xx body. Inspect the original
 * (findSale({ operationKey }) / getSaleStatus) before any replay.
 */
export class AmbiguousStateError extends TaxIDError {
  override name = 'AmbiguousStateError'
  constructor(message = 'Outcome unknown; inspect the original operation with the same idempotency key before any replay.', options: TaxIDErrorOptions = {}) {
    super(message, { ...options, ambiguous: true })
  }
}

/** 409 or 422 conflict (`IDEMPOTENCY_KEY_REUSED`, `FISCAL_IDENTITY_CONFLICT`, …). */
export class ConflictError extends TaxIDError { override name = 'ConflictError' }

/**
 * 409 IDEMPOTENT_RESULT_LOOKUP_REQUIRED / IDEMPOTENT_IDENTITY_UNAVAILABLE /
 * IDEMPOTENCY_SCOPE_UNBOUND, or 425 in flight. Ambiguous and a conflict.
 */
export class IdempotentOutcomeUnresolvedError extends ConflictError {
  override name = 'IdempotentOutcomeUnresolvedError'
  constructor(message: string, options: TaxIDErrorOptions = {}) {
    super(message, { ...options, ambiguous: true })
  }
}

/** {@link IdempotentOutcomeUnresolvedError} on a credit-note route. */
export class CreditNoteOutcomeUnresolvedError extends IdempotentOutcomeUnresolvedError {
  override name = 'CreditNoteOutcomeUnresolvedError'
}

export class CreditNoteConflictError extends ConflictError {
  override name = 'CreditNoteConflictError'
  existingCreditNoteId: number | null = null
  existingCuInvoiceNo: string | null = null
}

/** 422 CREDIT_NOTE_EXCEEDS_ORIGINAL / CREDIT_NOTE_QUANTITY_EXCEEDS_ORIGINAL. */
export class CreditNoteExceedsOriginalError extends TaxIDError {
  override name = 'CreditNoteExceedsOriginalError'
  remaining: string | null = null
  alreadyReversed: string | null = null
  originalItemSeq: number | null = null
  remainingQuantity: string | null = null
}

/**
 * 422 from a stock route whose body is the operation result with status `REJECTED`:
 * the control unit verifiably rejected it. Not ambiguous; correct and submit anew.
 */
export class StockRejectedError extends TaxIDError {
  override name = 'StockRejectedError'
  /** The rejected operation as the server recorded it. */
  result: Record<string, unknown> | null = null
}

export class ZReportAlreadyIssuedError extends ConflictError {
  override name = 'ZReportAlreadyIssuedError'
  reportDate: string | null = null
}

/** KRA application error (`resultCd` inside a 200 body). */
export class KRAResultError extends TaxIDError { override name = 'KRAResultError' }
export class KRAInvalidPinError extends KRAResultError { override name = 'KRAInvalidPinError' }
export class KRAVSCUMemoryFullError extends KRAResultError { override name = 'KRAVSCUMemoryFullError' }
export class KRADuplicateInvoiceError extends KRAResultError { override name = 'KRADuplicateInvoiceError' }
export class KRAInvalidItemCodeError extends KRAResultError { override name = 'KRAInvalidItemCodeError' }
export class KRAInvalidBranchError extends KRAResultError { override name = 'KRAInvalidBranchError' }
export class KRAServerError extends KRAResultError { override name = 'KRAServerError' }
export class KRADeviceInstalledError extends KRAResultError { override name = 'KRADeviceInstalledError' }

type KRAErrorClass = new (message: string, options?: TaxIDErrorOptions) => TaxIDError

export const KRA_ERROR_MAP: Readonly<Record<string, readonly [KRAErrorClass, string]>> = {
  '01': [AuthenticationError, 'Authentication failed'],
  '10': [KRAInvalidPinError, 'Invalid PIN Format: Expected A123456789B'],
  '11': [KRAVSCUMemoryFullError, 'VSCU Memory Full: Device storage is at capacity'],
  '12': [KRADuplicateInvoiceError, 'Duplicate Invoice Number'],
  '13': [KRAInvalidItemCodeError, 'Invalid Item Code'],
  '14': [KRAInvalidBranchError, 'Invalid Branch ID'],
  '20': [KRAServerError, 'KRA Server Processing Error'],
  '96': [KRAServerError, 'KRA System Error (transient)'],
  '99': [KRAServerError, 'KRA Unknown System Error'],
  E04: [KRAInvalidBranchError, 'Device/Branch Not Found'],
  E11: [KRAVSCUMemoryFullError, 'VSCU Memory Full (prefixed)'],
  '994': [KRADuplicateInvoiceError, 'Overlapping data (994) — original receipt evidence required'],
  '901': [KRAResultError, 'Device not valid (901) — verify device enrollment and environment'],
  '902': [KRADeviceInstalledError, 'Device installed (902) — verify retained identity and checkpoint'],
  '921': [KRAResultError, 'VSCU sequence error (code 921) — inspect the original operation and documented adapter contract'],
}

/** KRA success codes: OSCU 000, VSCU JAR 00, GavaConnect 0/0000, empty list 001. */
export const KRA_SUCCESS_CODES: ReadonlySet<string> = new Set(['0', '00', '000', '0000', '001'])
