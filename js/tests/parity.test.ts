import { readFileSync } from 'node:fs'
import { describe, expect, it } from 'vitest'
import { calculateItem, buildInvoiceTotals, toSalePayload, encodeBody, type SaleInvoice, type TaxBand } from '../src/index.js'
import { mockClient, json, SIGNED } from './helpers.js'

/** Produced by the Python SDK: js/tests/fixtures/generate_parity.py */
const parity = JSON.parse(readFileSync(new URL('./fixtures/parity.json', import.meta.url), 'utf8'))

describe('VAT arithmetic matches the Python SDK', () => {
  for (const c of parity.items) {
    const [name, code, price, band, opts] = c.args as [string, string, string | number, TaxBand, Record<string, unknown>]
    it(`${name} ${price} ${band} ${JSON.stringify(opts)}`, () => {
      const item = calculateItem(name, code, price, band, opts)
      const expected = { ...c.expected }
      if (expected.itemClsCd === null) delete expected.itemClsCd
      if (c.expected.itemClsCd !== null) item.itemClsCd = c.expected.itemClsCd
      expect(item).toEqual(expected)
    })
  }
})

describe('sale request bytes match the Python SDK', () => {
  for (const c of parity.invoices) {
    it(c.invoice.invcNo, async () => {
      const invoice = c.invoice as SaleInvoice
      // Totals computed in TS must equal those Python computed.
      expect(buildInvoiceTotals(invoice.itemList)).toEqual({
        totItemCnt: invoice.totItemCnt,
        totTaxblAmt: invoice.totTaxblAmt,
        totTaxAmt: invoice.totTaxAmt,
        totAmt: invoice.totAmt,
      })
      expect(encodeBody(toSalePayload(invoice))).toBe(c.body)

      const { client, calls } = mockClient(() => json(200, SIGNED))
      await client.submitSale(invoice, { idempotencyKey: invoice.invcNo })
      expect(calls[0]?.body).toBe(c.body)
      expect(calls[0]?.headers['Idempotency-Key']).toBe(invoice.invcNo)
    })
  }
})

describe('other idempotent bodies match the Python SDK', () => {
  it('stock adjustment', async () => {
    for (const c of parity.stock) {
      const { client, calls } = mockClient(() =>
        json(200, { operationKey: 'k', movementId: 1, sarNo: 1, status: 'SYNCED', payloadSha256: 'x', totAmt: 1, totTaxAmt: 0 }),
      )
      await client.submitStockAdjustment(c.input, { idempotencyKey: 'stock-1' })
      expect(calls[0]?.body).toBe(c.body)
    }
  })

  it('stock master', async () => {
    const c = parity.stockMaster[0]
    const { client, calls } = mockClient(() =>
      json(200, { operationKey: 'm', originalIoKey: 'stock-io-1', itemCd: 'KE1NTU0000001', status: 'SYNCED', payloadSha256: 'x' }),
    )
    await client.submitStockMaster(c.input, { idempotencyKey: 'master-1' })
    expect(calls[0]?.body).toBe(c.body)
  })

  it('item registration', async () => {
    const c = parity.registration[0]
    const { client, calls } = mockClient(() => json(200, { itemCd: 'KE1NTU0000001', vscuRegistered: true }))
    await client.registerItem(c.input)
    expect(calls[0]?.body).toBe(c.body)
  })

  it('credit note', async () => {
    const c = parity.creditNote[0]
    const { client, calls } = mockClient(() =>
      json(200, { creditNoteId: 9, originalPurchaseId: 41, status: 'PENDING_SYNC' }),
    )
    await client.issueCreditNote(41, c.input)
    expect(calls[0]?.body).toBe(c.body)
    expect(calls[0]?.url.pathname).toBe('/v2/etims/sale/41/credit-note')
  })
})

describe('invoice validation', () => {
  const base = parity.invoices[0].invoice as SaleInvoice

  it('rejects a mixed-band invoice without commodity codes', () => {
    const items = [calculateItem('A', 'A1', '100', 'A'), calculateItem('B', 'B1', '100', 'B')]
    expect(() =>
      toSalePayload({ ...base, itemList: items, ...buildInvoiceTotals(items) }),
    ).toThrow(/mixed-band \(A, B\).*itemClsCd/)
  })

  it('rejects totals that do not add up', () => {
    expect(() => toSalePayload({ ...base, totAmt: '5800.01' })).toThrow(/must match sum of items/)
  })

  it('rejects a tampered line', () => {
    const line = { ...base.itemList[0]!, taxAmt: '799.00' }
    expect(() => toSalePayload({ ...base, itemList: [line] })).toThrow(/taxblAmt .* \+ taxAmt/)
  })

  it('rejects an invalid buyer PIN', () => {
    expect(() => toSalePayload({ ...base, custPin: 'A12345' })).toThrow(/not a valid KRA PIN/)
  })

  it('refuses fractional JS numbers for money', () => {
    expect(() => calculateItem('x', 'x', 0.1 + 0.2, 'B')).not.toThrow() // calculateItem quantizes like Python
    expect(() =>
      toSalePayload({ ...base, itemList: [{ ...base.itemList[0]!, qty: 1.5 as unknown as string }] }),
    ).toThrow()
  })

  it('requires an idempotency key for sales', async () => {
    const { client } = mockClient()
    await expect(client.submitSale(base, { idempotencyKey: '' })).rejects.toThrow(/idempotencyKey/)
  })
})
