import { D, decimalString, q2, type DecimalInput } from './decimal.js'

/** KRA PIN: one uppercase letter, nine digits, one uppercase letter. */
export const KRA_PIN_PATTERN = /^[A-Z]\d{9}[A-Z]$/

/** A exempt 0%, B standard 16%, C zero-rated 0%, D non-VAT 0%, E special (historical 8%). */
export type TaxBand = 'A' | 'B' | 'C' | 'D' | 'E'
export const TAX_BANDS: readonly TaxBand[] = ['A', 'B', 'C', 'D', 'E']

export type FiscalStatus =
  | 'SIGNED'
  | 'PENDING_SYNC'
  | 'OUTCOME_UNKNOWN'
  | 'RECONCILIATION_REQUIRED'
  | 'NOT_SENT'
  | 'FAILED'
  | 'SYNCED'

export const FISCAL_STATUSES: readonly FiscalStatus[] = [
  'SIGNED', 'PENDING_SYNC', 'OUTCOME_UNKNOWN', 'RECONCILIATION_REQUIRED', 'NOT_SENT', 'FAILED', 'SYNCED',
]

/** One invoice line. All amounts are decimal strings, tax-inclusive. */
export interface ItemDetail {
  itemCd: string
  itemNm: string
  /** UN/CEFACT commodity code (8–10 digits). Required on every line of an itemised invoice. */
  itemClsCd?: string
  pkgUnitCd: string
  pkg: string
  qtyUnitCd: string
  qty: string
  uprc: string
  splyAmt: string
  dcRt: string
  dcAmt: string
  totAmt: string
  taxTyCd: TaxBand
  taxblAmt: string
  taxAmt: string
}

export type ItemDetailInput = Omit<
  ItemDetail,
  'pkgUnitCd' | 'pkg' | 'qtyUnitCd' | 'qty' | 'uprc' | 'splyAmt' | 'dcRt' | 'dcAmt' | 'totAmt' | 'taxblAmt' | 'taxAmt'
> & {
  pkgUnitCd?: string
  pkg?: DecimalInput
  qtyUnitCd?: string
  qty: DecimalInput
  uprc: DecimalInput
  splyAmt?: DecimalInput
  dcRt?: DecimalInput
  dcAmt?: DecimalInput
  totAmt: DecimalInput
  taxblAmt: DecimalInput
  taxAmt: DecimalInput
}

/** Payment type: 01 cash … 06 mobile money (KRA §4.7). */
export type PaymentType = '01' | '02' | '03' | '04' | '05' | '06' | '07' | '08' | '09'

export interface SaleInvoice {
  /** Selling taxpayer's PIN; must match the branch the key is bound to. */
  tin: string
  bhfId: string
  /** Your invoice number; sent as `clientReference`. */
  invcNo: string
  /** Buyer PIN for B2B; omit for retail. */
  custPin?: string
  custNm?: string
  pmtTyCd?: PaymentType
  /** yyyyMMddHHmmss */
  confirmDt: string
  totItemCnt: number
  totTaxblAmt: string
  totTaxAmt: string
  totAmt: string
  itemList: ItemDetail[]
}

function fail(message: string): never {
  throw new RangeError(message)
}

/** Build and check an item line (the Python SDK's `ItemDetail` validator). */
export function itemDetail(input: ItemDetailInput): ItemDetail {
  const money = (v: DecimalInput, f: string) => decimalString(v, f, false)
  const item: ItemDetail = {
    itemCd: input.itemCd,
    itemNm: input.itemNm,
    ...(input.itemClsCd !== undefined ? { itemClsCd: input.itemClsCd } : {}),
    pkgUnitCd: input.pkgUnitCd ?? 'NT',
    pkg: money(input.pkg ?? '1.0', 'pkg'),
    qtyUnitCd: input.qtyUnitCd ?? 'U',
    qty: money(input.qty, 'qty'),
    uprc: money(input.uprc, 'uprc'),
    splyAmt: money(input.splyAmt ?? '0.00', 'splyAmt'),
    dcRt: money(input.dcRt ?? '0.00', 'dcRt'),
    dcAmt: money(input.dcAmt ?? '0.00', 'dcAmt'),
    totAmt: money(input.totAmt, 'totAmt'),
    taxTyCd: input.taxTyCd,
    taxblAmt: money(input.taxblAmt, 'taxblAmt'),
    taxAmt: money(input.taxAmt, 'taxAmt'),
  }
  validateItem(item)
  return item
}

export function lineDiscount(item: ItemDetail): InstanceType<typeof D> {
  const dcAmt = new D(item.dcAmt)
  if (!dcAmt.eq(0)) return dcAmt
  const gross = new D(q2(new D(item.qty).times(item.uprc)))
  return new D(q2(gross.times(item.dcRt).div(100)))
}

export function validateItem(item: ItemDetail): void {
  if (!TAX_BANDS.includes(item.taxTyCd)) fail(`Unknown tax band '${item.taxTyCd}'`)
  const gross = new D(q2(new D(item.qty).times(item.uprc)))
  const dcRt = new D(item.dcRt)
  const dcAmt = new D(item.dcAmt)
  if (dcRt.lt(0) || dcAmt.lt(0)) fail('dcRt and dcAmt must not be negative.')
  if (dcRt.gt(100)) fail(`dcRt (${item.dcRt}) must not exceed 100.`)
  for (const [name, value] of [['dcRt', dcRt], ['dcAmt', dcAmt]] as const) {
    if (!value.round(2, 0).eq(value)) fail(`${name} (${value.toString()}) must have at most 2 decimal places.`)
  }
  if (!dcAmt.eq(0) && !dcRt.eq(0)) {
    const fromRate = q2(gross.times(dcRt).div(100))
    if (!dcAmt.eq(fromRate)) {
      fail(`dcAmt (${item.dcAmt}) must equal qty * uprc * dcRt / 100 = ${fromRate}; set only one of them.`)
    }
  }
  const discount = lineDiscount(item)
  if (discount.gt(gross)) fail(`Discount ${discount.toFixed(2)} exceeds the line amount qty * uprc = ${gross.toFixed(2)}.`)
  const expected = gross.minus(discount)
  if (!new D(item.totAmt).eq(expected)) {
    fail(`Math Error: totAmt (${item.totAmt}) must be exactly ${expected.toFixed(2)}.`)
  }
  if (q2(new D(item.taxblAmt).plus(item.taxAmt)) !== q2(new D(item.totAmt))) {
    fail(`Math Error: taxblAmt (${item.taxblAmt}) + taxAmt (${item.taxAmt}) must be exactly totAmt (${item.totAmt})`)
  }
}

export function validateInvoice(invoice: SaleInvoice): void {
  if (invoice.custPin !== undefined && !KRA_PIN_PATTERN.test(invoice.custPin)) {
    fail(`custPin '${invoice.custPin}' is not a valid KRA PIN (expected A000000000B).`)
  }
  if (!/^\d{14}$/.test(invoice.confirmDt)) fail(`confirmDt '${invoice.confirmDt}' must be yyyyMMddHHmmss`)
  if (invoice.itemList.length === 0) fail('itemList must contain at least one line')
  invoice.itemList.forEach(validateItem)
  const sum = invoice.itemList.reduce((acc, i) => acc.plus(i.totAmt), new D(0))
  if (q2(new D(invoice.totAmt)) !== q2(sum)) {
    fail(`Math Error: Invoice totAmt (${invoice.totAmt}) must match sum of items (${sum.toString()})`)
  }
}

export type CreditNoteReason =
  | '01' | '02' | '03' | '04' | '05' | '06' | '07' | '08' | '09' | '10' | '11' | '12'

export interface ReturnLine {
  originalItemSeq: number
  qty: string
}

export interface ItemRegistration {
  sku: string
  itemNm: string
  itemClsCd: string
  taxTyCd: TaxBand
  unitPrice: string
  qty?: string
  bcd?: string
  pkgUnitCd?: string
  qtyUnitCd?: string
}

export interface CustomerRegistration {
  pin: string
  name: string
}

export interface StockAdjustmentLine {
  itemCd: string
  itemNm: string
  /** M import/received (in), A adjustment (out), I issue/transfer (out). */
  ioType: 'M' | 'A' | 'I'
  pkgUnitCd?: string
  pkgQty?: string
  qtyUnitCd?: string
  qty: string
  prc: string
  totDcAmt?: string
  taxTyCd: TaxBand
  barcode?: string
}

export interface StockAdjustment {
  lines: StockAdjustmentLine[]
  custTin?: string
  custNm?: string
  remark?: string
  orgSarNo?: number
}

export interface StockMasterRequest {
  originalIoKey: string
  itemCd: string
  rsdQty: string
}

// ---- Responses ------------------------------------------------------------

export interface SaleResult {
  /** TaxID purchase id; also the VSCU invcNo. Use it for status lookups. */
  purchaseId: number
  status: FiscalStatus
  clientReference?: string | null
  requestId?: string | null
  /** Transaction classification, for example `SALE`. */
  type?: string | null
  /** Resolved supplier taxpayer name. */
  supplier?: string | null
  cuInvoiceNumber?: string | null
  sdcId?: string | null
  receiptSignature?: string | null
  kraQrPayload?: string | null
  vscuTimestamp?: string | null
  [extension: string]: unknown
}

export interface SaleStatusResult extends SaleResult {
  failureReason?: string | null
}

export interface SaleOriginalResult {
  purchaseId: number
  [extension: string]: unknown
}

export interface CreditNoteResult {
  creditNoteId: number
  originalPurchaseId: number
  status: FiscalStatus
  clientReference?: string | null
  requestId?: string | null
  cuInvoiceNumber?: string | null
  sdcId?: string | null
  receiptSignature?: string | null
  kraQrPayload?: string | null
  vscuTimestamp?: string | null
  /** CU invoice number of the original receipt. */
  originalRcptNo?: string | null
  [extension: string]: unknown
}

export interface StockOperationResult {
  operationKey: string
  movementId: number
  sarNo: number
  status: 'SYNCED' | 'REJECTED' | 'OUTCOME_UNKNOWN'
  payloadSha256: string
  totAmt: number | string
  totTaxAmt: number | string
  /** Always false: device acknowledgement is not KRA acknowledgement. */
  kraAcknowledged?: boolean
  syncedAt?: unknown
  tin?: string
  bhfId?: string
  observations?: Record<string, unknown>[] | null
  originalBusiness?: unknown
  transport?: unknown
  [extension: string]: unknown
}

export interface StockMasterResult {
  operationKey: string
  originalIoKey: string
  itemCd: string
  status: 'SYNCED' | 'REJECTED' | 'OUTCOME_UNKNOWN'
  payloadSha256: string
  kraAcknowledged?: boolean
  transport?: Record<string, unknown>[]
  [extension: string]: unknown
}

export interface BandTotals {
  count?: number
  taxableAmount?: number | string
  taxAmount?: number | string
  totalAmount?: number | string
}

export interface DailyReport {
  reportType?: 'X' | 'Z'
  reportDate?: string
  tin?: string
  branchId?: string
  generatedAt?: string
  summary?: {
    totalCount?: number
    totalAmount?: number | string
    totalTaxAmount?: number | string
    currency?: string
    taxBands?: Partial<Record<TaxBand, BandTotals>>
  }
  vscuSyncRequired?: boolean
  zReportNo?: number | null
  vscuAcknowledged?: boolean
  kraAcknowledged?: boolean
  closureScope?: string
  deviceFiscalCloseSupported?: boolean
  [extension: string]: unknown
}

export type JsonObject = Record<string, unknown>

/** Spring page envelope used by list routes. */
export interface Page<T> {
  content: T[]
  totalElements?: number
  totalPages?: number
  number?: number
  size?: number
  [extension: string]: unknown
}

export interface Item {
  id?: number
  sku?: string
  /** Server-generated fiscal item code. */
  itemCd?: string
  itemClsCd?: string
  itemNm?: string
  taxTyCd?: TaxBand
  pkgUnitCd?: string | null
  qtyUnitCd?: string | null
  bcd?: string | null
  useYn?: 'Y' | 'N'
  vscuRegistered?: boolean
  registered?: boolean
  registeredAt?: string | null
  [extension: string]: unknown
}

export interface Code {
  code: string
  name: string
}

export interface Commodity {
  code: string
  name: string
  taxBand?: string | null
  majorTarget?: string | null
  refreshedAt?: string | null
  source?: string
}

export interface Customer {
  pin: string
  name: string
  customerNumber?: string | null
  registered?: boolean
  vscuRegistered?: boolean
  [extension: string]: unknown
}

export interface CustomerLookup {
  pin: string
  status: 'FOUND' | 'NOT_FOUND' | 'UNVERIFIED'
  name?: string
  taxpayerStatus?: string
  protocol?: 'OSCU' | 'VSCU'
  branchRegistrationConfirmed?: boolean
  [extension: string]: unknown
}

export interface DeviceStatus {
  deviceId?: number
  tin?: string
  bhfId?: string
  dvcSrlNo?: string
  status?: string
  handshakeComplete?: boolean
  [extension: string]: unknown
}

export interface DeviceHealth {
  status: 'AVAILABLE' | 'UNAVAILABLE'
  scope?: string
  [extension: string]: unknown
}

export interface WebhookDelivery {
  id: number
  eventType: string
  status: string
  attemptCount: number
  payloadSha256: string
  lastError?: string | null
  parentDeliveryId?: number | null
  createdAt: string
  completedAt?: string | null
  [extension: string]: unknown
}

export interface WebhookDeliveryPage {
  content: WebhookDelivery[]
  number: number
  size: number
  totalElements: number
  totalPages: number
}

export interface WebhookSigningSecretStatus {
  configured: boolean
  createdAt?: string | null
  rotatedAt?: string | null
}

export interface WebhookSigningSecret {
  /** Standard Base64 of 32 bytes. Returned once: store it in a secret manager. */
  secret: string
  algorithm: string
  signatureHeader: string
  createdAt: string
  rotatedAt?: string | null
}

export interface RequestDiagnostics {
  requestId: string
  method?: string
  path?: string
  responseStatus?: number
  durationMs?: number
  createdAt?: string
  platformClientId?: number
  platformGrantId?: number
  capabilityId?: number
  [extension: string]: unknown
}

/** Platform branch-session scopes accepted by TaxID. */
export type Scope =
  | 'diagnostics:read' | 'withholding:approve' | 'withholding:read' | 'withholding:write'
  | 'sale:create' | 'sale:read' | 'credit-note:create' | 'reports:read' | 'reports:write'
  | 'items:read' | 'items:write' | 'webhooks:read' | 'webhooks:write' | 'reference:read'
  | 'stock:write' | 'customers:write' | 'device:read' | 'device:initialize'

/** Caller correlation key rules enforced by TaxID (sale and credit note). */
export const CLIENT_REFERENCE_PATTERN = /^[A-Za-z0-9._:/-]{1,100}$/

/** Fields that must be non-blank before a `SIGNED` result counts as signed. */
export const SIGNED_EVIDENCE_FIELDS = ['cuInvoiceNumber', 'sdcId', 'receiptSignature'] as const

export function hasSignedEvidence(body: unknown): boolean {
  if (typeof body !== 'object' || body === null) return false
  const record = body as Record<string, unknown>
  return record['status'] === 'SIGNED' && SIGNED_EVIDENCE_FIELDS.every(
    (f) => typeof record[f] === 'string' && (record[f] as string).trim() !== '',
  )
}
