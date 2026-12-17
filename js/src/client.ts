import { decimalString } from './decimal.js'
import {
  AmbiguousStateError,
  AuthenticationError,
  AuthorizationError,
  ConflictError,
  CreditNoteConflictError,
  CreditNoteExceedsOriginalError,
  CreditNoteOutcomeUnresolvedError,
  IdempotentOutcomeUnresolvedError,
  KRA_ERROR_MAP,
  KRA_SUCCESS_CODES,
  KRAConnectivityTimeoutError,
  KRAResultError,
  NotFoundError,
  OSCUUnavailableError,
  RateLimitError,
  SalesNotAcceptedError,
  ServiceUnavailableError,
  StockRejectedError,
  TaxIDError,
  WorkerDeferredError,
  WorkerStoppingError,
  ZReportAlreadyIssuedError,
  type ResponseMetadata,
} from './errors.js'
import {
  CUSTOMER_PIN_REQUIRED,
  validateResult,
  type ResultKind,
} from './validate.js'
import {
  CLIENT_REFERENCE_PATTERN,
  KRA_PIN_PATTERN,
  type Code,
  type Commodity,
  type Customer,
  type CustomerLookup,
  type DeviceHealth,
  type DeviceStatus,
  type Item,
  type Page,
  type RequestDiagnostics,
  type WebhookDelivery,
  type WebhookDeliveryPage,
  type WebhookSigningSecret,
  type WebhookSigningSecretStatus,
  type CreditNoteReason,
  type CreditNoteResult,
  type CustomerRegistration,
  type DailyReport,
  type ItemDetail,
  type ItemRegistration,
  type JsonObject,
  type ReturnLine,
  type SaleInvoice,
  type SaleOriginalResult,
  type SaleResult,
  type SaleStatusResult,
  type StockAdjustment,
  type StockMasterRequest,
  type StockMasterResult,
  type StockOperationResult,
} from './models.js'
import { encodeBody, toSaleLine, toSalePayload, type SalePayload } from './payload.js'

export const DEFAULT_BASE_URL = 'https://api.taxid.co.ke'

/** Non-enumerable key carrying HTTP metadata on returned objects; never part of the wire body. */
export const RESPONSE_METADATA: unique symbol = Symbol.for('taxid.responseMetadata')

export type WithMetadata<T> = T & { readonly [RESPONSE_METADATA]: ResponseMetadata }

export function getResponseMetadata(value: unknown): ResponseMetadata | undefined {
  if (typeof value !== 'object' || value === null) return undefined
  return (value as { [RESPONSE_METADATA]?: ResponseMetadata })[RESPONSE_METADATA]
}

export interface TaxIDClientOptions {
  /** Branch API key or a branch session token. Defaults to TAXID_API_KEY. */
  apiKey?: string
  /** Workspace API origin. Defaults to TAXID_API_URL, then https://api.taxid.co.ke. */
  baseUrl?: string
  /** Per-request timeout. Default 30 000 ms. */
  timeoutMs?: number
  /** Inject a fetch implementation (tests, proxies, edge runtimes). */
  fetch?: typeof fetch
}

export type SaleLookup =
  | { clientReference: string }
  | { operationKey: string }
  | { requestId: string }
  | { transactionId: string }

export interface CreditNoteOptions {
  /** Stable correction identity. A clientReference or idempotencyKey is required. */
  clientReference?: string
  idempotencyKey?: string
  reason?: string
  reasonCode?: CreditNoteReason
  /** Select original lines; omit to reverse all remaining quantities. */
  returnLines?: ReturnLine[]
}

export type MetadataKind = 'CODES' | 'CLASSIFICATIONS' | 'NOTICES'

const MUTATING = new Set(['POST', 'PUT', 'PATCH', 'DELETE'])
const UNRESOLVED_IDEMPOTENCY = new Set([
  'IDEMPOTENT_RESULT_LOOKUP_REQUIRED',
  'IDEMPOTENT_IDENTITY_UNAVAILABLE',
  'IDEMPOTENCY_SCOPE_UNBOUND',
])
const MACHINE_CODE = /^[A-Z][A-Z0-9_]+$/
/** Failures that prove the request never reached the server. */
const NOT_SENT_CODES = new Set([
  'ECONNREFUSED', 'ENOTFOUND', 'EAI_AGAIN', 'EHOSTUNREACH', 'ENETUNREACH', 'UND_ERR_CONNECT_TIMEOUT',
])

const RESULT_ROUTES: ReadonlyArray<readonly [RegExp, ResultKind]> = [
  [/\/v2\/etims\/sale$/, 'sale'],
  [/\/v2\/etims\/sales\/[^/]+\/status$/, 'saleStatus'],
  [/\/v2\/etims\/sales\/search$/, 'saleStatus'],
  [/\/v2\/etims\/sales\/[^/]+\/original$/, 'saleOriginal'],
  [/\/v2\/etims\/sale\/[^/]+\/credit-note$/, 'creditNote'],
  [/\/v2\/etims\/stock\/adjustment$/, 'stockOperation'],
  [/\/v2\/etims\/stock\/operations\/[^/]+$/, 'stockOperation'],
  [/\/v2\/etims\/stock\/master$/, 'stockMaster'],
  [/\/v2\/etims\/stock\/master\/operations\/[^/]+$/, 'stockMaster'],
]
const CREDIT_NOTE_PATH = /\/v2\/etims\/sale\/[^/]+\/credit-note$/
const STOCK_PATH = /\/v2\/etims\/stock\/(adjustment|master)$/

function unresolvedType(path: string): typeof IdempotentOutcomeUnresolvedError {
  return CREDIT_NOTE_PATH.test(path) ? CreditNoteOutcomeUnresolvedError : IdempotentOutcomeUnresolvedError
}

interface RequestOptions {
  json?: unknown
  form?: FormData
  idempotencyKey?: string
  query?: Record<string, string>
  /** The route returns a JSON array (reference lists). */
  array?: boolean
}

interface ErrorFields {
  body: JsonObject
  message: string
  code: string | null
}

function readEnv(name: string): string | undefined {
  const env = (globalThis as { process?: { env?: Record<string, string | undefined> } }).process?.env
  const value = env?.[name]?.trim()
  return value ? value : undefined
}

function attachMetadata<T extends object>(value: T, metadata: ResponseMetadata): WithMetadata<T> {
  Object.defineProperty(value, RESPONSE_METADATA, { value: metadata, enumerable: false })
  return value as WithMetadata<T>
}

/**
 * TaxID eTIMS client. One instance per branch credential; safe to share across requests.
 *
 *   const client = new TaxIDClient({ apiKey: process.env.TAXID_API_KEY })
 *   const receipt = await client.submitSale(invoice, { idempotencyKey: 'INV-0001' })
 */
export class TaxIDClient {
  readonly baseUrl: string
  readonly #apiKey: string
  readonly #timeoutMs: number
  readonly #fetch: typeof fetch

  constructor(options: TaxIDClientOptions = {}) {
    const apiKey = options.apiKey ?? readEnv('TAXID_API_KEY')
    if (!apiKey) throw new AuthenticationError('An API key is required (apiKey or TAXID_API_KEY).')
    this.#apiKey = apiKey
    this.baseUrl = (options.baseUrl ?? readEnv('TAXID_API_URL') ?? DEFAULT_BASE_URL).trim().replace(/\/+$/, '')
    this.#timeoutMs = options.timeoutMs ?? 30_000
    const f = options.fetch ?? globalThis.fetch
    if (typeof f !== 'function') throw new TypeError('No fetch implementation available; pass options.fetch.')
    this.#fetch = f
  }

  /** Never exposes the key. */
  toJSON(): { baseUrl: string } {
    return { baseUrl: this.baseUrl }
  }

  // ---- Sales --------------------------------------------------------------

  /**
   * Submit a sale. A 202 `PENDING_SYNC` is accepted, not signed: follow it with
   * getSaleStatus(purchaseId). On AmbiguousStateError keep the same key and look
   * the original up; never resubmit under a new key.
   */
  async submitSale(invoice: SaleInvoice, options: { idempotencyKey: string }): Promise<WithMetadata<SaleResult>> {
    requireKey(options?.idempotencyKey, 'submitSale')
    checkClientReference(invoice.invcNo, 'invcNo (sent as clientReference)')
    return this.#request('POST', '/v2/etims/sale', {
      json: toSalePayload(invoice),
      idempotencyKey: options.idempotencyKey,
    }) as Promise<WithMetadata<SaleResult>>
  }

  /** Send a flat `/v2` sale body you built yourself (see SalePayload). */
  async submitSalePayload(payload: SalePayload, options: { idempotencyKey: string }): Promise<WithMetadata<SaleResult>> {
    requireKey(options?.idempotencyKey, 'submitSalePayload')
    if (payload.clientReference !== undefined) checkClientReference(payload.clientReference, 'clientReference')
    return this.#request('POST', '/v2/etims/sale', {
      json: payload,
      idempotencyKey: options.idempotencyKey,
    }) as Promise<WithMetadata<SaleResult>>
  }

  /**
   * Current outcome by TaxID purchaseId (not the KRA invoice sequence). Poll with
   * backoff and jitter; RECONCILIATION_REQUIRED can still become SIGNED.
   */
  async getSaleStatus(purchaseId: number): Promise<WithMetadata<SaleStatusResult>> {
    return this.#request('GET', `/v2/etims/sales/${positiveId(purchaseId, 'purchaseId')}/status`) as Promise<
      WithMetadata<SaleStatusResult>
    >
  }

  /** Inspect one original sale after a timeout, without submitting. */
  async findSale(lookup: SaleLookup): Promise<WithMetadata<SaleStatusResult>> {
    const entries = Object.entries(lookup).filter(([, v]) => v !== undefined && v !== null)
    if (entries.length !== 1) throw new RangeError('Supply exactly one original sale lookup identity')
    return this.#request('GET', '/v2/etims/sales/search', {
      query: Object.fromEntries(entries) as Record<string, string>,
    }) as Promise<WithMetadata<SaleStatusResult>>
  }

  async getSaleOriginal(purchaseId: number): Promise<WithMetadata<SaleOriginalResult>> {
    return this.#request('GET', `/v2/etims/sales/${positiveId(purchaseId, 'purchaseId')}/original`) as Promise<
      WithMetadata<SaleOriginalResult>
    >
  }

  /** Return original quantities. Omitted returnLines reverse the remaining quantities. */
  async issueCreditNote(purchaseId: number, options: CreditNoteOptions): Promise<WithMetadata<CreditNoteResult>> {
    if (!options?.clientReference && !options?.idempotencyKey) {
      throw new RangeError('Credit notes require a stable clientReference or idempotencyKey')
    }
    if (options.clientReference !== undefined) checkClientReference(options.clientReference, 'clientReference')
    if (options.idempotencyKey !== undefined) requireKey(options.idempotencyKey, 'issueCreditNote')
    const body: JsonObject = {}
    if (options.clientReference !== undefined) body['clientReference'] = options.clientReference
    if (options.reason !== undefined) body['reason'] = options.reason
    if (options.returnLines !== undefined) {
      body['returnLines'] = options.returnLines.map((l) => ({
        originalItemSeq: positiveId(l.originalItemSeq, 'originalItemSeq'),
        qty: decimalString(l.qty, 'qty', false),
      }))
    }
    if (options.reasonCode !== undefined) body['reasonCode'] = options.reasonCode
    return this.#request('POST', `/v2/etims/sale/${positiveId(purchaseId, 'purchaseId')}/credit-note`, {
      ...(Object.keys(body).length > 0 ? { json: body } : {}),
      ...(options.idempotencyKey !== undefined ? { idempotencyKey: options.idempotencyKey } : {}),
    }) as Promise<WithMetadata<CreditNoteResult>>
  }

  // ---- Items and customers --------------------------------------------------

  /** Register a catalogue item. `sku` is yours; TaxID owns the fiscal item code. */
  async registerItem(item: ItemRegistration | ItemDetail): Promise<WithMetadata<Item>> {
    let payload: unknown
    if ('sku' in item) {
      if (!/^[0-9]{8,10}$/.test(item.itemClsCd)) throw new RangeError('itemClsCd must be 8–10 digits')
      payload = {
        sku: item.sku,
        itemNm: item.itemNm,
        itemClsCd: item.itemClsCd,
        taxTyCd: item.taxTyCd,
        unitPrice: decimalString(item.unitPrice, 'unitPrice', false),
        qty: decimalString(item.qty ?? '1', 'qty', false),
        bcd: item.bcd ?? null,
        pkgUnitCd: item.pkgUnitCd ?? 'NT',
        qtyUnitCd: item.qtyUnitCd ?? 'U',
      }
    } else {
      if (!item.itemClsCd) throw new RangeError('Item registration requires itemClsCd')
      payload = toSaleLine(item)
    }
    return this.#request('POST', '/v2/etims/items', { json: payload }) as Promise<WithMetadata<Item>>
  }

  /** A page of this branch's registered items. */
  async listItems(options: { page?: number; size?: number } = {}): Promise<WithMetadata<Page<Item>>> {
    return this.#request('GET', '/v2/etims/items', { query: pageQuery(options) }) as Promise<WithMetadata<Page<Item>>>
  }

  /** Deactivate an item (useYn=N). It stays in history. */
  async deactivateItem(sku: string): Promise<WithMetadata<JsonObject>> {
    if (!sku) throw new RangeError('sku is required')
    return this.#request('DELETE', `/v2/etims/items/${encodeURIComponent(sku)}`) as Promise<WithMetadata<JsonObject>>
  }

  /** Register a CSV catalogue. A 207 means some rows failed: check `failed`. */
  async bulkImportItems(csv: Blob | string, filename = 'items.csv'): Promise<WithMetadata<JsonObject>> {
    const form = new FormData()
    const blob = typeof csv === 'string' ? new Blob([csv], { type: 'text/csv' }) : csv
    form.append('file', blob, filename)
    return this.#request('POST', '/v2/etims/items/bulk-import', { form }) as Promise<WithMetadata<JsonObject>>
  }

  /** Read taxpayer information; does not register a customer. */
  async lookupCustomer(pin: string): Promise<WithMetadata<CustomerLookup>> {
    if (!KRA_PIN_PATTERN.test(pin)) throw new RangeError(CUSTOMER_PIN_REQUIRED)
    return this.#request('GET', '/v2/etims/customers/lookup', { query: { pin } }) as Promise<WithMetadata<CustomerLookup>>
  }

  async registerCustomer(registration: CustomerRegistration): Promise<WithMetadata<Customer>> {
    if (!KRA_PIN_PATTERN.test(registration.pin)) throw new RangeError(CUSTOMER_PIN_REQUIRED)
    if (!registration.name || registration.name.length > 60) throw new RangeError('name must be 1–60 characters')
    return this.#request('POST', '/v2/etims/customers', {
      json: { pin: registration.pin, name: registration.name },
    }) as Promise<WithMetadata<Customer>>
  }

  // ---- KRA reference data ---------------------------------------------------

  /** Tax band codes A to E with their names. */
  async taxBands(): Promise<Code[]> {
    return (await this.#request('GET', '/v2/etims/reference/tax-bands', { array: true })) as Code[]
  }

  /** Payment type codes 01 to 07 with their names. */
  async paymentTypes(): Promise<Code[]> {
    return (await this.#request('GET', '/v2/etims/reference/payment-types', { array: true })) as Code[]
  }

  /** Search cached KRA item classification codes by code or name fragment. */
  async searchCommodityCodes(
    options: { q?: string; page?: number; size?: number } = {},
  ): Promise<WithMetadata<Page<Commodity>>> {
    const query = pageQuery(options)
    if (options.q) query['q'] = options.q
    return this.#request('GET', '/v2/etims/reference/commodity-codes', { query }) as Promise<WithMetadata<Page<Commodity>>>
  }

  /** Safe metadata for one of your requests, by its X-Request-Id. */
  async requestDiagnostics(requestId: string): Promise<WithMetadata<RequestDiagnostics>> {
    if (!requestId) throw new RangeError('requestId is required')
    return this.#request('GET', `/v2/etims/diagnostics/requests/${encodeURIComponent(requestId)}`) as Promise<
      WithMetadata<RequestDiagnostics>
    >
  }

  // ---- Webhooks -------------------------------------------------------------

  /**
   * Branch webhook operations. Verify inbound deliveries with
   * `verifyWebhookRequest` from `taxid-etims/webhooks`.
   */
  get webhooks(): {
    test(): Promise<WithMetadata<WebhookDelivery>>
    deliveries(options?: { page?: number; size?: number }): Promise<WithMetadata<WebhookDeliveryPage>>
    retry(deliveryId: number): Promise<WithMetadata<WebhookDelivery>>
    signingSecretStatus(): Promise<WithMetadata<WebhookSigningSecretStatus>>
    issueSigningSecret(): Promise<WithMetadata<WebhookSigningSecret>>
  } {
    const call = <T>(method: string, path: string, query?: Record<string, string>) =>
      this.#request(method, path, query ? { query } : {}) as Promise<WithMetadata<T>>
    return {
      test: () => call<WebhookDelivery>('POST', '/v2/etims/webhooks/test'),
      deliveries: (options = {}) =>
        call<WebhookDeliveryPage>('GET', '/v2/etims/webhooks/deliveries', pageQuery({ page: 0, size: 25, ...options })),
      retry: async (deliveryId) =>
        call<WebhookDelivery>('POST', `/v2/etims/webhooks/deliveries/${positiveId(deliveryId, 'deliveryId')}/retry`),
      signingSecretStatus: () => call<WebhookSigningSecretStatus>('GET', '/v2/etims/webhooks/signing-secret'),
      // Never keyed: TaxID refuses an Idempotency-Key here so the secret is never cached.
      issueSigningSecret: () => call<WebhookSigningSecret>('POST', '/v2/etims/webhooks/signing-secret'),
    }
  }

  // ---- Device ---------------------------------------------------------------

  async deviceStatus(): Promise<WithMetadata<DeviceStatus>> {
    return this.#request('GET', '/v2/etims/device') as Promise<WithMetadata<DeviceStatus>>
  }

  /** Read-only protocol probe; does not prove central KRA synchronisation. */
  async deviceHealth(): Promise<WithMetadata<DeviceHealth>> {
    return this.#request('GET', '/v2/etims/device/health') as Promise<WithMetadata<DeviceHealth>>
  }

  /** Engineering support and restrictions; never authorization or KRA approval. */
  async capabilities(): Promise<WithMetadata<JsonObject>> {
    return this.#request('GET', '/v2/etims/device/capabilities') as Promise<WithMetadata<JsonObject>>
  }

  async deviceMonitoring(): Promise<WithMetadata<JsonObject>> {
    return this.#request('GET', '/v2/etims/device/monitoring') as Promise<WithMetadata<JsonObject>>
  }

  /** KRA codes, classifications or notices since a yyyyMMddHHmmss cursor. */
  async metadata(kind: MetadataKind, since = '20000101000000'): Promise<WithMetadata<JsonObject>> {
    if (!['CODES', 'CLASSIFICATIONS', 'NOTICES'].includes(kind) || !/^\d{14}$/.test(since)) {
      throw new RangeError('Supported metadata kind and fourteen-digit cursor required')
    }
    return this.#request('GET', '/v2/etims/device/metadata', { query: { kind, since } }) as Promise<
      WithMetadata<JsonObject>
    >
  }

  /** Initialise the stored branch identity; inspect OUTCOME_UNKNOWN without replay. */
  async initializeBranch(): Promise<WithMetadata<JsonObject>> {
    return this.#request('POST', '/v2/etims/init') as Promise<WithMetadata<JsonObject>>
  }

  /**
   * READY confirms the checkpoint; OUTCOME_UNKNOWN or KEY_REQUIRED need recovery, not resend.
   * Operator only: TaxID restricts this route to admin keys and leaves it out of the public
   * contract, so branch keys and platform sessions get 403.
   */
  async initializeDeviceHandshake(): Promise<WithMetadata<JsonObject>> {
    return this.#request('GET', '/v2/etims/init-handshake') as Promise<WithMetadata<JsonObject>>
  }

  // ---- Stock ----------------------------------------------------------------

  /** Independent stock movement. The server assigns sarNo and computes totals. */
  async submitStockAdjustment(
    adjustment: StockAdjustment,
    options: { idempotencyKey: string },
  ): Promise<WithMetadata<StockOperationResult>> {
    requireKey(options?.idempotencyKey, 'submitStockAdjustment', 'Stock requires a stable idempotencyKey')
    if (adjustment.lines.length === 0) throw new RangeError('At least one stock line required')
    if (adjustment.custTin !== undefined && !KRA_PIN_PATTERN.test(adjustment.custTin)) {
      throw new RangeError(`custTin '${adjustment.custTin}' is not a valid KRA PIN.`)
    }
    const body: JsonObject = {
      lines: adjustment.lines.map((l) => {
        if (!['M', 'A', 'I'].includes(l.ioType)) throw new RangeError("ioType must be 'M', 'A' or 'I'")
        const qty = decimalString(l.qty, 'qty', false)
        if (!(Number(qty) > 0)) throw new RangeError('Stock quantity must be greater than 0')
        const line: JsonObject = {
          itemCd: l.itemCd,
          itemNm: l.itemNm,
          ioType: l.ioType,
          pkgUnitCd: l.pkgUnitCd ?? 'NT',
          pkgQty: decimalString(l.pkgQty ?? '1', 'pkgQty', false),
          qtyUnitCd: l.qtyUnitCd ?? 'U',
          qty,
          prc: decimalString(l.prc, 'prc', false),
          totDcAmt: decimalString(l.totDcAmt ?? '0', 'totDcAmt', false),
          taxTyCd: l.taxTyCd,
        }
        if (l.barcode !== undefined) line['barcode'] = l.barcode
        return line
      }),
    }
    if (adjustment.custTin !== undefined) body['custTin'] = adjustment.custTin
    if (adjustment.custNm !== undefined) body['custNm'] = adjustment.custNm
    if (adjustment.remark !== undefined) body['remark'] = adjustment.remark
    body['orgSarNo'] = adjustment.orgSarNo ?? 0
    return this.#request('POST', '/v2/etims/stock/adjustment', {
      json: body,
      idempotencyKey: options.idempotencyKey,
    }) as Promise<WithMetadata<StockOperationResult>>
  }

  async inspectStockOperation(operationKey: string): Promise<WithMetadata<StockOperationResult>> {
    return this.#request('GET', `/v2/etims/stock/operations/${encodeURIComponent(operationKey)}`) as Promise<
      WithMetadata<StockOperationResult>
    >
  }

  /** Supplied absolute remaining quantity after confirmed original stock I/O. */
  async submitStockMaster(
    request: StockMasterRequest,
    options: { idempotencyKey: string },
  ): Promise<WithMetadata<StockMasterResult>> {
    requireKey(options?.idempotencyKey, 'submitStockMaster', 'Stock master requires a stable idempotencyKey')
    return this.#request('POST', '/v2/etims/stock/master', {
      json: {
        originalIoKey: request.originalIoKey,
        itemCd: request.itemCd,
        rsdQty: decimalString(request.rsdQty, 'rsdQty', false),
      },
      idempotencyKey: options.idempotencyKey,
    }) as Promise<WithMetadata<StockMasterResult>>
  }

  async inspectStockMaster(operationKey: string): Promise<WithMetadata<StockMasterResult>> {
    return this.#request('GET', `/v2/etims/stock/master/operations/${encodeURIComponent(operationKey)}`) as Promise<
      WithMetadata<StockMasterResult>
    >
  }

  // ---- Reports --------------------------------------------------------------

  /** Interim totals for a date (YYYY-MM-DD; the server defaults to today). Safe at any time. */
  async getXReport(date?: string): Promise<WithMetadata<DailyReport>> {
    return this.#request('GET', '/v2/reports/daily-x', dateQuery(date)) as Promise<WithMetadata<DailyReport>>
  }

  /** End-of-day local aggregate, once per date. Not a KRA acknowledgement. */
  async getZReport(date?: string): Promise<WithMetadata<DailyReport>> {
    try {
      return (await this.#request('POST', '/v2/reports/daily-z', dateQuery(date))) as WithMetadata<DailyReport>
    } catch (error) {
      if (error instanceof ConflictError && !(error instanceof ZReportAlreadyIssuedError)) {
        const z = new ZReportAlreadyIssuedError(`Z-Report already issued for date=${date}: ${error.message}`, {
          code: error.code,
          body: error.body,
        })
        copyResponseFields(error, z)
        z.reportDate = date ?? null
        throw z
      }
      throw error
    }
  }

  // ---- Transport ------------------------------------------------------------

  /** Escape hatch for routes not wrapped yet. Same error mapping and validation. */
  request(method: string, path: string, options: RequestOptions = {}): Promise<unknown> {
    return this.#request(method, path, options)
  }

  async #request(method: string, path: string, options: RequestOptions = {}): Promise<unknown> {
    const upper = method.toUpperCase()
    const mutating = MUTATING.has(upper)
    const idempotencyKey = options.idempotencyKey ?? null
    const url = new URL(`${this.baseUrl}/${path.replace(/^\/+/, '')}`)
    for (const [k, v] of Object.entries(options.query ?? {})) url.searchParams.set(k, v)

    const headers: Record<string, string> = {
      Authorization: `Bearer ${this.#apiKey}`,
      Accept: 'application/json',
      'X-TIaaS-Service': 'Handshake',
    }
    if (idempotencyKey) headers['Idempotency-Key'] = idempotencyKey
    let body: string | FormData | undefined
    if (options.form) body = options.form
    else if (options.json !== undefined) {
      headers['Content-Type'] = 'application/json'
      body = encodeBody(options.json)
    }

    let response: Response
    try {
      response = await this.#fetch(url, {
        method: upper,
        headers,
        ...(body !== undefined ? { body } : {}),
        signal: AbortSignal.timeout(this.#timeoutMs),
      })
    } catch (cause) {
      throw transportError(cause, mutating, idempotencyKey)
    }

    const text = await response.text().catch(() => '')
    const fields = errorFields(text, response.status)
    const metadata: ResponseMetadata = {
      httpStatus: response.status,
      requestId: response.headers.get('X-Request-Id') ?? stringOrNull(fields.body['requestId']),
      environment: response.headers.get('X-TaxID-Environment') ?? stringOrNull(fields.body['environment']),
      retryAfter: response.headers.get('Retry-After'),
    }
    const resultKind = RESULT_ROUTES.find(([re]) => re.test(url.pathname))?.[1]

    try {
      const parsed = parseBody(response.status, text, fields, upper, url.pathname, idempotencyKey, options.array === true)
      if (resultKind !== undefined) {
        const problem = validateResult(resultKind, parsed)
        if (problem !== null) {
          const message = `Malformed or incomplete fiscal outcome (${problem}); retain the original identity and inspect its status before replay.`
          throw mutating ? new AmbiguousStateError(message, { idempotencyKey }) : new TaxIDError(message)
        }
      }
      if (typeof parsed === 'object' && parsed !== null) return attachMetadata(parsed, metadata)
      return parsed
    } catch (error) {
      if (!(error instanceof TaxIDError)) throw error
      let mapped = error
      if (
        resultKind !== undefined && response.ok && mutating && !mapped.ambiguous && mapped.resultCd === null
      ) {
        mapped = new AmbiguousStateError(
          'Unusable fiscal mutation response; inspect the original operation before replay.',
          { idempotencyKey, cause: error },
        )
      }
      mapped.responseMetadata = metadata
      mapped.httpStatus = metadata.httpStatus
      mapped.requestId = metadata.requestId
      mapped.environment = metadata.environment
      mapped.retryAfter = metadata.retryAfter
      mapped.idempotencyKey = idempotencyKey
      if (mapped.code === null && fields.code !== null && !response.ok) mapped.code = fields.code
      throw mapped
    }
  }
}

// ---- Helpers -----------------------------------------------------------------

// TaxID accepts 1-200 characters without control characters (IdempotencyFilter).
const IDEMPOTENCY_KEY = /^[^\u0000-\u001f\u007f]{1,200}$/

function requireKey(key: string | undefined, method: string, message?: string): asserts key is string {
  if (typeof key !== 'string' || key.trim() === '') {
    throw new RangeError(message ?? `${method} requires a stable idempotencyKey (for example your invoice number).`)
  }
  if (!IDEMPOTENCY_KEY.test(key)) {
    throw new RangeError('idempotencyKey must be 1-200 characters without control characters')
  }
}

function checkClientReference(value: string, field: string): void {
  if (!CLIENT_REFERENCE_PATTERN.test(value)) {
    throw new RangeError(
      `${field} must be 1-100 characters of letters, digits and . _ : / - (TaxID rejects others)`,
    )
  }
}

function pageQuery(options: { page?: number; size?: number }): Record<string, string> {
  const query: Record<string, string> = {}
  if (options.page !== undefined) {
    if (!Number.isSafeInteger(options.page) || options.page < 0) throw new RangeError('page must be a non-negative integer')
    query['page'] = String(options.page)
  }
  if (options.size !== undefined) {
    if (!Number.isSafeInteger(options.size) || options.size < 1) throw new RangeError('size must be a positive integer')
    query['size'] = String(options.size)
  }
  return query
}

function dateQuery(date: string | undefined): { query?: Record<string, string> } {
  return date === undefined ? {} : { query: { date: isoDate(date) } }
}

function positiveId(value: number, field: string): number {
  if (!Number.isSafeInteger(value) || value < 1) throw new RangeError(`${field} must be a positive integer`)
  return value
}

function isoDate(date: string): string {
  if (!/^\d{4}-\d{2}-\d{2}$/.test(date)) throw new RangeError('date must be YYYY-MM-DD')
  return date
}

function stringOrNull(value: unknown): string | null {
  return typeof value === 'string' ? value : null
}

function copyResponseFields(from: TaxIDError, to: TaxIDError): void {
  to.responseMetadata = from.responseMetadata
  to.httpStatus = from.httpStatus
  to.requestId = from.requestId
  to.environment = from.environment
  to.retryAfter = from.retryAfter
  to.idempotencyKey = from.idempotencyKey
}

function errorFields(text: string, status: number): ErrorFields {
  let body: JsonObject = {}
  try {
    const parsed: unknown = JSON.parse(text)
    if (typeof parsed === 'object' && parsed !== null && !Array.isArray(parsed)) body = parsed as JsonObject
  } catch {
    // non-JSON body: fall back to text
  }
  const pick = (k: string) => (typeof body[k] === 'string' && body[k] !== '' ? (body[k] as string) : null)
  const message = pick('message') ?? pick('detail') ?? pick('error') ?? pick('title') ?? (text.slice(0, 200) || `HTTP ${status}`)
  const rawCode = body['code'] ?? body['errorCode']
  return { body, message, code: rawCode === undefined || rawCode === null ? null : String(rawCode) }
}

function transportError(cause: unknown, mutating: boolean, idempotencyKey: string | null): TaxIDError {
  const code = (cause as { cause?: { code?: string } } | null)?.cause?.code
  if (code !== undefined && NOT_SENT_CODES.has(code)) {
    return new ServiceUnavailableError(`TaxID unreachable (${code}); the request was not sent.`, {
      retryable: true, idempotencyKey, cause,
    })
  }
  if (mutating) {
    const error = new AmbiguousStateError(undefined, { idempotencyKey, cause })
    error.requiresReconciliation = true
    return error
  }
  return new ServiceUnavailableError('TaxID request failed before a response was received.', { idempotencyKey, cause })
}

function raise503(fields: ErrorFields, mutating: boolean, idempotencyKey: string | null): never {
  const { body, message, code } = fields
  let error: TaxIDError
  if ('oscu_code' in body) {
    const oscu = new OSCUUnavailableError(
      message || `OSCU Temporarily Unavailable (code ${String(body['oscu_code'])})`,
      { ambiguous: mutating, resultCd: String(body['oscu_code']), idempotencyKey, body },
    )
    oscu.oscuCode = String(body['oscu_code'])
    error = oscu
  } else if (code === 'KRA_CONNECTIVITY_TIMEOUT') {
    error = new KRAConnectivityTimeoutError(
      'KRA connectivity timeout: the VSCU 24-hour offline ceiling was reached; sales are suspended until it syncs.',
      { code, idempotencyKey, body },
    )
  } else if (code === 'WORKER_STOPPING') {
    error = new WorkerStoppingError(`TaxID fiscal worker is stopping (HTTP 503): ${message}`, {
      code, retryable: true, idempotencyKey, body,
    })
  } else if (code === 'SALES_NOT_ACCEPTED') {
    error = new SalesNotAcceptedError(
      `TaxID process does not accept sales; nothing was stored or sent (HTTP 503): ${message} Point baseUrl at the TaxID API origin.`,
      { code, idempotencyKey, body },
    )
  } else {
    const detail = code ? ` [${code}]` : ''
    const text = `TaxID service unavailable (HTTP 503)${detail}: ${message}`
    error = mutating
      ? new AmbiguousStateError(`${text} The original may have been applied; inspect it before any replay.`, {
          code, idempotencyKey, body,
        })
      : new ServiceUnavailableError(text, { code, idempotencyKey, body })
  }
  if (body['vscu_code'] !== undefined && body['vscu_code'] !== null) error.vscuCode = String(body['vscu_code'])
  error.requiresReconciliation = mutating && !error.retryable && !(error instanceof SalesNotAcceptedError)
  throw error
}

function parseBody(
  status: number,
  text: string,
  fields: ErrorFields,
  method: string,
  path: string,
  idempotencyKey: string | null,
  array = false,
): unknown {
  const mutating = MUTATING.has(method)
  const { body, message } = fields
  let { code } = fields
  const opts = { code, idempotencyKey, body }

  if (status === 503) raise503(fields, mutating, idempotencyKey)

  if (status >= 400) {
    switch (status) {
      case 409: {
        if (code === null && typeof body['error'] === 'string' && MACHINE_CODE.test(body['error'])) code = body['error']
        const msg = `Conflict (HTTP 409)${code ? ` [${code}]` : ''}: ${message}`
        if (code !== null && UNRESOLVED_IDEMPOTENCY.has(code)) {
          throw new (unresolvedType(path))(
            `${msg} Retain the original idempotency key and look up the original operation; do not resubmit under a new key.`,
            { ...opts, code },
          )
        }
        if (path.includes('/credit-note')) {
          const e = new CreditNoteConflictError(msg, { ...opts, code })
          e.existingCreditNoteId = typeof body['existingCreditNoteId'] === 'number' ? body['existingCreditNoteId'] : null
          e.existingCuInvoiceNo = stringOrNull(body['existingCuInvoiceNo'])
          throw e
        }
        throw new ConflictError(msg, { ...opts, code })
      }
      case 425:
        throw new (unresolvedType(path))(
          `Request with this idempotency key is still in flight (HTTP 425): ${message} Retain the original key and inspect its status before considering replay.`,
          opts,
        )
      case 422: {
        if (code === 'IDEMPOTENCY_KEY_REUSED' || code === 'FISCAL_IDENTITY_CONFLICT') throw new ConflictError(message, opts)
        if (code === 'CREDIT_NOTE_EXCEEDS_ORIGINAL' || code === 'CREDIT_NOTE_QUANTITY_EXCEEDS_ORIGINAL') {
          const e = new CreditNoteExceedsOriginalError(message, opts)
          const asDecimal = (v: unknown) => (v === undefined || v === null ? null : String(v))
          e.remaining = asDecimal(body['remaining'])
          e.alreadyReversed = asDecimal(body['alreadyReversed'])
          e.originalItemSeq = typeof body['originalItemSeq'] === 'number' ? body['originalItemSeq'] : null
          e.remainingQuantity = asDecimal(body['remainingQuantity'])
          throw e
        }
        if (STOCK_PATH.test(path) && body['status'] === 'REJECTED' && typeof body['operationKey'] === 'string') {
          const e = new StockRejectedError(
            'The control unit rejected this stock operation (HTTP 422); correct it and submit a new operation.',
            { code: 'REJECTED', idempotencyKey, body },
          )
          e.result = body
          throw e
        }
        if (body['vscu_code'] !== undefined || body['oscu_code'] !== undefined) {
          const e = new TaxIDError(`Control unit rejected the request (HTTP 422): ${message}`, {
            code, resultCd: String(body['vscu_code'] ?? body['oscu_code']), idempotencyKey, body,
          })
          if (body['vscu_code'] !== undefined) e.vscuCode = String(body['vscu_code'])
          throw e
        }
        break
      }
      case 401:
        throw new AuthenticationError(
          `Authentication failed (HTTP 401)${code ? ` [${code}]` : ''}: ${message}. Verify the API key is set and active.`,
          opts,
        )
      case 403:
        if (code === 'WORKER_DEFERRED') {
          throw new WorkerDeferredError(`TaxID fiscal worker deferred the request (HTTP 403): ${message}`, {
            ...opts, retryable: true,
          })
        }
        throw new AuthorizationError(`Authorization denied (HTTP 403)${code ? ` [${code}]` : ''}: ${message}`, opts)
      case 404: {
        const e = new NotFoundError(`Resource not found (HTTP 404)${code ? ` [${code}]` : ''}: ${message}`, opts)
        e.taxidNotFound = body['status'] === 'ERROR' && body['code'] === 'NOT_FOUND' && typeof body['message'] === 'string'
        throw e
      }
      case 429:
        throw new RateLimitError(`Rate limited (HTTP 429)${code ? ` [${code}]` : ''}: ${message}`, opts)
      case 500:
      case 502:
      case 504:
        if (mutating) throw new AmbiguousStateError(undefined, opts)
        throw new ServiceUnavailableError(`TaxID unavailable (HTTP ${status}).`, opts)
    }
    throw new TaxIDError(`TaxID returned HTTP ${status}${code ? ` [${code}]` : ''}: ${message}`, opts)
  }

  if (status === 204 || status === 205) return {}
  let data: unknown
  try {
    data = JSON.parse(text)
  } catch (cause) {
    if (mutating) {
      throw new AmbiguousStateError('Unreadable mutation response; inspect the original operation before retrying.', {
        idempotencyKey, cause,
      })
    }
    throw new TaxIDError(`Non-JSON response from TaxID [${status}]: ${text.slice(0, 200)}`)
  }
  if (array && Array.isArray(data) && status >= 200 && status < 300) return data
  if (typeof data !== 'object' || data === null || Array.isArray(data)) {
    throw new TaxIDError(`Unexpected response format: expected JSON object, got ${Array.isArray(data) ? 'array' : typeof data}`)
  }
  raiseForResultCode(data as JsonObject, status, mutating, idempotencyKey)
  return data
}

function raiseForResultCode(body: JsonObject, status: number, mutating: boolean, idempotencyKey: string | null): void {
  if (!('resultCd' in body)) return
  const resultCd = String(body['resultCd']).trim()
  if (KRA_SUCCESS_CODES.has(resultCd)) return
  const resultMsg = typeof body['resultMsg'] === 'string' ? body['resultMsg'] : 'Unknown KRA error'
  const mapped = KRA_ERROR_MAP[resultCd]
  const error = mapped
    ? new mapped[0](`${mapped[1]}: ${resultMsg}`, { resultCd, idempotencyKey, body })
    : new KRAResultError(`KRA Error [${resultCd}]: ${resultMsg}`, { resultCd, idempotencyKey, body })
  error.resultCd = resultCd
  error.httpStatus = status
  error.requiresReconciliation = mutating
  throw error
}
