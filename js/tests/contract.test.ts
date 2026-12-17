import { readFileSync } from 'node:fs'
import Ajv2020 from 'ajv/dist/2020.js'
import addFormats from 'ajv-formats'
import { parse } from 'yaml'
import { describe, expect, it } from 'vitest'
import { calculateItem, buildInvoiceTotals, type SaleInvoice } from '../src/index.js'
import { json, mockClient, SIGNED, type Captured } from './helpers.js'

/**
 * Contract test: every request the SDK sends must validate against the OpenAPI
 * request schema for its route, so the spec and the SDK cannot drift apart.
 */
const spec = parse(readFileSync(new URL('../../openapi/taxid-v2.yaml', import.meta.url), 'utf8'))
const parity = JSON.parse(readFileSync(new URL('./fixtures/parity.json', import.meta.url), 'utf8'))

const ajv = new (Ajv2020 as unknown as typeof Ajv2020.default)({ strict: false, allErrors: true })
;(addFormats as unknown as typeof addFormats.default)(ajv)
ajv.addSchema({ $id: 'spec', components: spec.components })

function schemaFor(path: string, method: string): object | undefined {
  const op = spec.paths[path]?.[method.toLowerCase()]
  const schema = op?.requestBody?.content?.['application/json']?.schema
  return schema ? JSON.parse(JSON.stringify(schema).replaceAll('"#/components', '"spec#/components')) : undefined
}

function specPath(pathname: string): string {
  const templated = Object.keys(spec.paths).find((p) =>
    new RegExp(`^${p.replace(/\{[^}]+\}/g, '[^/]+')}$`).test(pathname),
  )
  if (!templated) throw new Error(`No spec path for ${pathname}`)
  return templated
}

function check(req: Captured) {
  const path = specPath(req.url.pathname)
  const op = spec.paths[path][req.method.toLowerCase()]
  expect(op, `${req.method} ${path} is in the spec`).toBeDefined()
  if (typeof req.body === 'string') {
    const schema = schemaFor(path, req.method)
    expect(schema, `${req.method} ${path} declares a JSON body`).toBeDefined()
    const validate = ajv.compile(schema!)
    const ok = validate(JSON.parse(req.body))
    expect(ok, `${req.method} ${path}: ${ajv.errorsText(validate.errors)}`).toBe(true)
  }
  const needsKey = (op.parameters ?? []).some(
    (p: { $ref?: string }) => p.$ref === '#/components/parameters/IdempotencyKey',
  )
  if (needsKey) expect(req.headers['Idempotency-Key']).toBeTruthy()
}

function validateResponse(path: string, method: string, status: string, body: unknown) {
  const schema = spec.paths[path][method].responses[status]?.content?.['application/json']?.schema
  const validate = ajv.compile(JSON.parse(JSON.stringify(schema).replaceAll('"#/components', '"spec#/components')))
  expect(validate(body), ajv.errorsText(validate.errors)).toBe(true)
}

describe('requests conform to the OpenAPI spec', () => {
  it('every sale in the parity fixture', async () => {
    for (const c of parity.invoices) {
      const { client, calls } = mockClient(() => json(200, SIGNED))
      await client.submitSale(c.invoice as SaleInvoice, { idempotencyKey: c.invoice.invcNo })
      check(calls[0]!)
    }
  })

  it('every other route the client wraps', async () => {
    const { client, calls } = mockClient((req) => {
      const p = req.url.pathname
      if (p.includes('credit-note')) return json(200, { creditNoteId: 1, originalPurchaseId: 41, status: 'PENDING_SYNC' })
      if (p.includes('/stock/master')) return json(200, { operationKey: 'm', originalIoKey: 'o', itemCd: 'i', status: 'SYNCED', payloadSha256: 'x' })
      if (p.includes('/stock/')) return json(200, { operationKey: 'k', movementId: 1, sarNo: 1, status: 'SYNCED', payloadSha256: 'x', totAmt: 1, totTaxAmt: 0 })
      if (p.includes('/sales/') || p.endsWith('/sale')) return json(200, SIGNED)
      return json(200, {})
    })
    const item = calculateItem('Soda', 'SODA-500', '70', 'B', { qty: 2, itemClsCd: '5059690800' })
    await client.issueCreditNote(41, { clientReference: 'CN-1', reasonCode: '06', returnLines: [{ originalItemSeq: 1, qty: '1' }] })
    await client.issueCreditNote(41, { idempotencyKey: 'CN-2' })
    await client.registerItem(parity.registration[0].input)
    await client.registerItem(item)
    await client.registerCustomer({ pin: 'P051234567A', name: 'Duka la Mfano Ltd' })
    await client.lookupCustomer('P051234567A')
    for (const c of parity.stock) await client.submitStockAdjustment(c.input, { idempotencyKey: 's' })
    await client.submitStockMaster(parity.stockMaster[0].input, { idempotencyKey: 'm' })
    await client.inspectStockOperation('s')
    await client.inspectStockMaster('m')
    await client.getSaleStatus(41)
    await client.getSaleOriginal(41)
    await client.findSale({ clientReference: 'INV-0001' })
    await client.deviceStatus()
    await client.deviceHealth()
    await client.capabilities()
    await client.deviceMonitoring()
    await client.metadata('CLASSIFICATIONS', '20260101000000')
    await client.initializeBranch()
    await client.getXReport('2026-12-07')
    await client.getZReport('2026-12-07')
    expect(calls.length).toBe(22)
    calls.forEach(check)
  })
})

it('the operator-only handshake stays out of the public contract, as on the backend', () => {
  expect(spec.paths['/v2/etims/init-handshake']).toBeUndefined()
})

describe('documented responses conform to the spec', () => {
  it('sale, status, credit note and report shapes', () => {
    validateResponse('/v2/etims/sale', 'post', '200', SIGNED)
    validateResponse('/v2/etims/sale', 'post', '202', { purchaseId: 41, status: 'PENDING_SYNC', extra: 1 })
    validateResponse('/v2/etims/sales/{purchaseId}/status', 'get', '200', { ...SIGNED, failureReason: null })
    validateResponse('/v2/etims/sale/{purchaseId}/credit-note', 'post', '201', {
      creditNoteId: 9, originalPurchaseId: 41, status: 'SIGNED', cuInvoiceNumber: 'a', sdcId: 'b', receiptSignature: 'c',
    })
    // Shape documented in the Python SDK's reports module.
    validateResponse('/v2/reports/daily-x', 'get', '200', {
      reportType: 'X', reportDate: '2026-03-20', tin: 'A000123456B', branchId: '00', generatedAt: '2026-03-20T10:00:00Z',
      summary: {
        totalCount: 10, totalAmount: 100000.0, totalTaxAmount: 12000.0, currency: 'KES',
        taxBands: { B: { count: 5, taxableAmount: 43103.45, taxAmount: 6896.55, totalAmount: 50000.0 } },
      },
      vscuSyncRequired: false,
    })
  })

  it('rejects a body that sends both taxBand and items', () => {
    const items = [calculateItem('A', 'A1', '100', 'B', { itemClsCd: '10101601' })]
    const invoice = { tin: 'A000123456B', bhfId: '00', invcNo: 'X', confirmDt: '20261207145500', itemList: items, ...buildInvoiceTotals(items) }
    void invoice
    const validate = ajv.compile(schemaFor('/v2/etims/sale', 'POST')!)
    expect(validate({
      supplierPin: 'A000123456B', clientReference: 'X', amount: '100.00', invoiceDate: '2026-12-07',
      itemDescription: 'A', taxAmount: '13.79', pmtTyCd: '01', taxBand: 'B',
      items: [{ sku: 'A1', itemNm: 'A', taxTyCd: 'B', qty: '1', unitPrice: '100.00' }],
    })).toBe(false)
  })
})
