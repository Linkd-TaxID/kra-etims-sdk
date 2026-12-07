import { FISCAL_STATUSES, hasSignedEvidence } from './models.js'

/**
 * Structural checks on fiscal outcome bodies, mirroring the Python SDK's strict
 * pydantic result models. A failure on a mutation is ambiguous, never success.
 */
export type ResultKind = 'sale' | 'saleStatus' | 'saleOriginal' | 'creditNote' | 'stockOperation' | 'stockMaster'

export const CUSTOMER_PIN_REQUIRED = 'A valid KRA PIN is required (A000000000B).'

const STOCK_STATUSES = ['SYNCED', 'REJECTED', 'OUTCOME_UNKNOWN']
const OPTIONAL_STRINGS = [
  'clientReference', 'requestId', 'cuInvoiceNumber', 'sdcId', 'receiptSignature', 'kraQrPayload', 'vscuTimestamp',
]

const isPositiveInt = (v: unknown) => typeof v === 'number' && Number.isSafeInteger(v) && v > 0
const isInt = (v: unknown) => typeof v === 'number' && Number.isSafeInteger(v)
const isOptionalString = (v: unknown) => v === undefined || v === null || typeof v === 'string'
const isDecimalLike = (v: unknown) =>
  (typeof v === 'number' && Number.isFinite(v)) || (typeof v === 'string' && /^-?\d+(\.\d+)?$/.test(v))

/** Returns null when valid, otherwise a short reason. */
export function validateResult(kind: ResultKind, value: unknown): string | null {
  if (typeof value !== 'object' || value === null || Array.isArray(value)) return 'not a JSON object'
  const body = value as Record<string, unknown>

  switch (kind) {
    case 'sale':
    case 'saleStatus':
    case 'creditNote': {
      if (kind === 'creditNote') {
        if (!isPositiveInt(body['creditNoteId'])) return 'creditNoteId missing or invalid'
        if (!isPositiveInt(body['originalPurchaseId'])) return 'originalPurchaseId missing or invalid'
      } else if (!isPositiveInt(body['purchaseId'])) {
        return 'purchaseId missing or invalid'
      }
      if (!FISCAL_STATUSES.includes(body['status'] as never)) return `unknown status ${JSON.stringify(body['status'])}`
      for (const f of OPTIONAL_STRINGS) if (!isOptionalString(body[f])) return `${f} must be a string or null`
      if (kind === 'saleStatus' && !isOptionalString(body['failureReason'])) return 'failureReason must be a string or null'
      if (body['status'] === 'SIGNED' && !hasSignedEvidence(body)) {
        return 'SIGNED without CU invoice number, device identity and receipt signature'
      }
      return null
    }
    case 'saleOriginal':
      return isPositiveInt(body['purchaseId']) ? null : 'purchaseId missing or invalid'
    case 'stockOperation':
      if (typeof body['operationKey'] !== 'string') return 'operationKey missing'
      if (!isInt(body['movementId']) || !isInt(body['sarNo'])) return 'movementId/sarNo missing'
      if (!STOCK_STATUSES.includes(body['status'] as string)) return 'unknown stock status'
      if (typeof body['payloadSha256'] !== 'string') return 'payloadSha256 missing'
      if (!isDecimalLike(body['totAmt']) || !isDecimalLike(body['totTaxAmt'])) return 'totals missing'
      return null
    case 'stockMaster':
      for (const f of ['operationKey', 'originalIoKey', 'itemCd', 'payloadSha256']) {
        if (typeof body[f] !== 'string') return `${f} missing`
      }
      if (!STOCK_STATUSES.includes(body['status'] as string)) return 'unknown stock status'
      return null
  }
}
