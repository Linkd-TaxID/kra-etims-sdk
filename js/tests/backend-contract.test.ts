import { readFileSync } from 'node:fs'
import Ajv2020 from 'ajv/dist/2020.js'
import addFormats from 'ajv-formats'
import { parse } from 'yaml'
import { describe, expect, it } from 'vitest'
import {
  AmbiguousStateError,
  CreditNoteOutcomeUnresolvedError,
  IdempotentOutcomeUnresolvedError,
  SalesNotAcceptedError,
  ServiceUnavailableError,
  StockRejectedError,
  TaxIDError,
  ZReportAlreadyIssuedError,
  buildInvoiceTotals,
  calculateItem,
  type SaleInvoice,
} from '../src/index.js'
import { json, mockClient } from './helpers.js'

/**
 * Bodies below are built from the TaxID backend's own records and handlers
 * (Linkd-TaxID/taxID 39e7abd): SaleResponse, CreditNoteResponse, StockOperationResult,
 * StockController, DeviceOnboardingController, CustomerRegistrationController,
 * ItemController, KraReferenceController, ReportController, WebhookOperationsController,
 * GlobalExceptionHandler, IdempotencyFilter and SalesNotAcceptedException.
 */
const spec = parse(readFileSync(new URL('../../openapi/taxid-v2.yaml', import.meta.url), 'utf8'))
const ajv = new (Ajv2020 as unknown as typeof Ajv2020.default)({ strict: false, allErrors: true })
;(addFormats as unknown as typeof addFormats.default)(ajv)
ajv.addSchema({ $id: 'spec', components: spec.components })

function conforms(path: string, method: string, status: string, body: unknown) {
  const op = spec.paths[path]?.[method]
  expect(op, `${method} ${path}`).toBeDefined()
  let response = op.responses[status]
  expect(response, `${method} ${path} ${status}`).toBeDefined()
  if (response.$ref) response = spec.components.responses[response.$ref.split('/').pop()]
  const schema = response.content['application/json'].schema
  const validate = ajv.compile(JSON.parse(JSON.stringify(schema).replaceAll('"#/components', '"spec#/components')))
  expect(validate(body), `${method} ${path} ${status}: ${ajv.errorsText(validate.errors)}`).toBe(true)
}

const items = [calculateItem('Consulting', 'SRV-001', '5800', 'B')]
const invoice: SaleInvoice = {
  tin: 'A000123456B', bhfId: '00', invcNo: 'INV-0001', confirmDt: '20261207145500', itemList: items,
  ...buildInvoiceTotals(items),
}
const KEY = { idempotencyKey: 'INV-0001' }

const SALE = {
  purchaseId: 10432, clientReference: 'INV-0001', requestId: 'req-1', status: 'SIGNED', type: 'SALE',
  supplier: 'Registered taxpayer A000123456B (self)', cuInvoiceNumber: 'KRACU0100000001/1 NS',
  sdcId: 'KRACU0100000001', receiptSignature: 'V249J39CFJ48HE2W',
  kraQrPayload: '07122026#145500#KRACU0100000001#1#internal#V249J39CFJ48HE2W', vscuTimestamp: '20261207145501',
}

describe('success bodies the backend returns', () => {
  it('sale 200 SIGNED carries type and supplier', async () => {
    conforms('/v2/etims/sale', 'post', '200', SALE)
    const { client } = mockClient(() => json(200, SALE))
    const r = await client.submitSale(invoice, KEY)
    expect(r.type).toBe('SALE')
    expect(r.supplier).toContain('A000123456B')
  })

  it('sale 202 PENDING_SYNC has null receipt fields', async () => {
    const pending = { ...SALE, status: 'PENDING_SYNC', cuInvoiceNumber: null, sdcId: null, receiptSignature: null, kraQrPayload: null, vscuTimestamp: null }
    conforms('/v2/etims/sale', 'post', '202', pending)
    const { client } = mockClient(() => json(202, pending))
    expect((await client.submitSale(invoice, KEY)).status).toBe('PENDING_SYNC')
  })

  it('status RECONCILIATION_REQUIRED with a failure reason', async () => {
    const body = { purchaseId: 10432, clientReference: 'INV-0001', requestId: 'req-1', status: 'RECONCILIATION_REQUIRED',
      cuInvoiceNumber: null, sdcId: null, receiptSignature: null, kraQrPayload: null, vscuTimestamp: null,
      failureReason: 'Not sent: dispatch refused before reaching the control unit' }
    conforms('/v2/etims/sales/{purchaseId}/status', 'get', '200', body)
    const { client } = mockClient(() => json(200, body))
    expect((await client.getSaleStatus(10432)).failureReason).toMatch(/^Not sent/)
  })

  it('credit note 201 includes originalRcptNo', async () => {
    const body = { creditNoteId: 10440, originalPurchaseId: 10432, clientReference: 'CN-1', requestId: 'req-2',
      status: 'SIGNED', cuInvoiceNumber: 'KRACU0100000002/2 NC', sdcId: 'KRACU0100000001', receiptSignature: 'X',
      kraQrPayload: 'q', vscuTimestamp: '20261207150000', originalRcptNo: 'KRACU0100000001/1 NS' }
    conforms('/v2/etims/sale/{purchaseId}/credit-note', 'post', '201', body)
    const { client } = mockClient(() => json(201, body))
    expect((await client.issueCreditNote(10432, { clientReference: 'CN-1' })).originalRcptNo).toBe('KRACU0100000001/1 NS')
  })

  it('stock adjustment 201 SYNCED and 202 OUTCOME_UNKNOWN return the result', async () => {
    const base = { operationKey: 'stk-1', movementId: 5, sarNo: 3, payloadSha256: 'ab'.repeat(32), totAmt: 1800.0,
      totTaxAmt: 0, syncedAt: null, tin: 'A000123456B', bhfId: '00', kraAcknowledged: false, observations: [],
      originalBusiness: {}, transport: {} }
    for (const [status, http] of [['SYNCED', 201], ['OUTCOME_UNKNOWN', 202]] as const) {
      conforms('/v2/etims/stock/adjustment', 'post', String(http), { ...base, status })
      const { client } = mockClient(() => json(http, { ...base, status }))
      const r = await client.submitStockAdjustment(
        { lines: [{ itemCd: 'KE1NTU0000001', itemNm: 'Flour', ioType: 'M', qty: '10', prc: '180', taxTyCd: 'A' }] },
        { idempotencyKey: 'stk-1' })
      expect(r.status).toBe(status)
    }
  })

  it('items, customers, reference, device and webhook shapes', async () => {
    const item = { id: 1, sku: 'FLOUR-2KG', itemCd: 'KE1NTU0000001', itemClsCd: '10101601', itemNm: 'Maize flour 2kg',
      taxTyCd: 'A', pkgUnitCd: 'NT', qtyUnitCd: 'U', bcd: null, useYn: 'Y', vscuRegistered: true, registered: true,
      registeredAt: '2026-12-07T11:55:00Z' }
    conforms('/v2/etims/items', 'post', '200', item)
    conforms('/v2/etims/items', 'get', '200', { content: [item], totalElements: 1, totalPages: 1, number: 0, size: 20 })
    conforms('/v2/etims/customers', 'post', '200', { pin: 'P051234567A', name: 'Duka la Mfano Ltd', customerNumber: '000001', registered: true, vscuRegistered: true })
    conforms('/v2/etims/customers/lookup', 'get', '200', { pin: 'P051234567A', branchRegistrationConfirmed: false, protocol: 'VSCU', status: 'FOUND', name: 'Duka la Mfano Ltd', taxpayerStatus: 'A' })
    conforms('/v2/etims/reference/tax-bands', 'get', '200', [{ code: 'A', name: 'Exempt' }, { code: 'B', name: 'Standard VAT 16%' }])
    conforms('/v2/etims/reference/commodity-codes', 'get', '200', { content: [{ code: '10101601', name: 'Maize', taxBand: 'A', majorTarget: 'N', refreshedAt: '2026-12-01T00:00:00Z', source: 'LOCAL_SHARED_CONTROL_UNIT_CACHE' }], totalElements: 1 })
    conforms('/v2/etims/device', 'get', '200', { deviceId: 1, tin: 'A000123456B', bhfId: '00', dvcSrlNo: 'SYNTH-001', status: 'READY', handshakeComplete: true })
    conforms('/v2/etims/device/health', 'get', '503', { status: 'UNAVAILABLE', scope: 'branch' })
    conforms('/v2/etims/webhooks/deliveries', 'get', '200', { content: [{ id: 3, eventType: 'webhook.test', status: 'DELIVERED', attemptCount: 1, payloadSha256: 'ab', lastError: null, parentDeliveryId: null, createdAt: '2026-12-07T12:00:00Z', completedAt: '2026-12-07T12:00:01Z' }], number: 0, size: 25, totalElements: 1, totalPages: 1 })
    conforms('/v2/etims/webhooks/signing-secret', 'post', '200', { secret: Buffer.alloc(32).toString('base64'), algorithm: 'HmacSHA256', signatureHeader: 'X-TIaaS-Signature', createdAt: '2026-12-07T12:00:00Z', rotatedAt: null })
    conforms('/v2/platform/branch-sessions', 'post', '200', { accessToken: 'txd_branch_synthetic', expiresAt: '2026-12-07T12:15:00Z', capabilityId: 9, grantId: 42, environment: 'SANDBOX', scopes: ['sale:create'] })
  })

  it('X and Z reports leave the date to the server when omitted', async () => {
    const { client, calls } = mockClient(() => json(200, { reportType: 'X', reportDate: '2026-12-07' }))
    await client.getXReport()
    await client.getXReport('2026-12-06')
    expect(calls[0]!.url.search).toBe('')
    expect(calls[1]!.url.searchParams.get('date')).toBe('2026-12-06')
  })
})

describe('error bodies the backend returns', () => {
  it('503 SALES_NOT_ACCEPTED on a sale is not ambiguous', async () => {
    const body = { status: 'ERROR', code: 'SALES_NOT_ACCEPTED', message: 'This process does not accept sales; nothing was stored or sent. Use the TaxID API origin.' }
    const { client } = mockClient(() => json(503, body))
    const e = await client.submitSale(invoice, KEY).catch((x) => x)
    expect(e).toBeInstanceOf(SalesNotAcceptedError)
    expect(e).toBeInstanceOf(ServiceUnavailableError)
    expect(e.ambiguous).toBe(false)
    expect(e.retryable).toBe(false)
    expect(e.requiresReconciliation).toBe(false)
    expect(e.message).toMatch(/baseUrl/)
  })

  it('503 transient VSCU problem details stay ambiguous on a mutation and carry vscuCode', async () => {
    const body = { type: 'https://docs.taxid.co.ke/errors/vscu-signing', title: 'VSCU Temporarily Unavailable', status: 503, detail: 'busy', vscu_code: '96', transient: true }
    const { client } = mockClient(() => json(503, body))
    const e = await client.submitSale(invoice, KEY).catch((x) => x)
    expect(e).toBeInstanceOf(AmbiguousStateError)
    expect(e.vscuCode).toBe('96')
  })

  it('422 terminal VSCU rejection is definitive, not ambiguous', async () => {
    const body = { title: 'VSCU Terminal Rejection', status: 422, detail: 'Invalid item code', vscu_code: '13', transient: false }
    const { client } = mockClient(() => json(422, body))
    const e = await client.submitSale(invoice, KEY).catch((x) => x)
    expect(e).toBeInstanceOf(TaxIDError)
    expect(e).not.toBeInstanceOf(AmbiguousStateError)
    expect(e.vscuCode).toBe('13')
    expect(e.resultCd).toBe('13')
    expect(e.requiresReconciliation).toBe(false)
  })

  it('422 REJECTED stock result surfaces as StockRejectedError with the result', async () => {
    const body = { operationKey: 'stk-2', movementId: 6, sarNo: 4, status: 'REJECTED', payloadSha256: 'cd', totAmt: 5, totTaxAmt: 0, kraAcknowledged: false }
    conforms('/v2/etims/stock/adjustment', 'post', '422', body)
    const { client } = mockClient(() => json(422, body))
    const e = await client.submitStockAdjustment(
      { lines: [{ itemCd: 'X', itemNm: 'Y', ioType: 'A', qty: '1', prc: '5', taxTyCd: 'B' }] }, { idempotencyKey: 'stk-2' },
    ).catch((x) => x)
    expect(e).toBeInstanceOf(StockRejectedError)
    expect(e.ambiguous).toBe(false)
    expect(e.result.operationKey).toBe('stk-2')
  })

  it('409/425 unresolved claims on a credit note use the credit-note subclass', async () => {
    for (const [status, code] of [[409, 'IDEMPOTENT_RESULT_LOOKUP_REQUIRED'], [425, 'IDEMPOTENT_RESULT_LOOKUP_REQUIRED']] as const) {
      const { client } = mockClient(() => json(status, { status: 'ERROR', code, message: 'unresolved' }))
      const e = await client.issueCreditNote(10432, { idempotencyKey: 'cn-1' }).catch((x) => x)
      expect(e).toBeInstanceOf(CreditNoteOutcomeUnresolvedError)
      expect(e).toBeInstanceOf(IdempotentOutcomeUnresolvedError)
      expect(e.ambiguous).toBe(true)
    }
  })

  it('409 Z_REPORT_ALREADY_ISSUED carries code and legacy error', async () => {
    const body = { status: 'ERROR', code: 'Z_REPORT_ALREADY_ISSUED', error: 'Z_REPORT_ALREADY_ISSUED', message: 'Z-Report already issued' }
    conforms('/v2/reports/daily-z', 'post', '409', body)
    const { client } = mockClient(() => json(409, body))
    const e = await client.getZReport('2026-12-07').catch((x) => x)
    expect(e).toBeInstanceOf(ZReportAlreadyIssuedError)
    expect(e.code).toBe('Z_REPORT_ALREADY_ISSUED')
  })

  it('400 VALIDATION_FAILED keeps violations on the error body', async () => {
    const body = { status: 'ERROR', code: 'VALIDATION_FAILED', message: 'Request validation failed.', violations: [{ field: 'pmtTyCd', message: 'pmtTyCd must be 01-07' }] }
    conforms('/v2/etims/sale', 'post', '400', body)
    const { client } = mockClient(() => json(400, body))
    const e = await client.submitSale(invoice, KEY).catch((x) => x)
    expect(e.code).toBe('VALIDATION_FAILED')
    expect(e.body.violations[0].field).toBe('pmtTyCd')
  })
})

describe('inputs the backend would reject are refused before sending', () => {
  it('idempotency keys must be 1-200 characters without control characters', async () => {
    const { client, calls } = mockClient(() => json(200, SALE))
    await expect(client.submitSale(invoice, { idempotencyKey: 'x'.repeat(201) })).rejects.toThrow(/1-200/)
    await expect(client.submitSale(invoice, { idempotencyKey: 'INV\n1' })).rejects.toThrow(/control/)
    await client.submitSale(invoice, { idempotencyKey: 'x'.repeat(200) })
    expect(calls).toHaveLength(1)
  })

  it('clientReference follows TaxID pattern for sales and credit notes', async () => {
    const { client, calls } = mockClient(() => json(200, SALE))
    await expect(client.submitSale({ ...invoice, invcNo: 'INV 0001' }, KEY)).rejects.toThrow(/clientReference/)
    await expect(client.submitSale({ ...invoice, invcNo: 'x'.repeat(101) }, KEY)).rejects.toThrow(/1-100/)
    await expect(client.issueCreditNote(1, { clientReference: 'CN#1' })).rejects.toThrow(/clientReference/)
    await client.submitSale({ ...invoice, invcNo: 'INV-2026/12:0001.a_b' }, { idempotencyKey: 'k' })
    expect(calls).toHaveLength(1)
  })

  it('new routes send the paths and queries the backend maps', async () => {
    const { client, calls } = mockClient((req) =>
      json(200, req.url.pathname.includes('reference/tax') || req.url.pathname.includes('payment') ? [] : { content: [] }))
    await client.listItems({ page: 1, size: 50 })
    await client.deactivateItem('FLOUR 2KG')
    await client.taxBands()
    await client.paymentTypes()
    await client.searchCommodityCodes({ q: 'maize', size: 10 })
    await client.requestDiagnostics('req-1')
    await client.webhooks.deliveries()
    expect(calls.map((c) => `${c.method} ${c.url.pathname}${c.url.search}`)).toEqual([
      'GET /v2/etims/items?page=1&size=50',
      'DELETE /v2/etims/items/FLOUR%202KG',
      'GET /v2/etims/reference/tax-bands',
      'GET /v2/etims/reference/payment-types',
      'GET /v2/etims/reference/commodity-codes?size=10&q=maize',
      'GET /v2/etims/diagnostics/requests/req-1',
      'GET /v2/etims/webhooks/deliveries?page=0&size=25',
    ])
    expect(calls.every((c) => c.headers['Idempotency-Key'] === undefined)).toBe(true)
  })

  it('issuing a webhook signing secret never sends an Idempotency-Key', async () => {
    const { client, calls } = mockClient(() => json(200, { secret: 's', algorithm: 'HmacSHA256', signatureHeader: 'X-TIaaS-Signature', createdAt: 'x' }))
    await client.webhooks.issueSigningSecret()
    expect(calls[0]!.headers['Idempotency-Key']).toBeUndefined()
  })
})
