import { D, isZero, q2 } from './decimal.js'
import { validateInvoice, type ItemDetail, type SaleInvoice, type TaxBand } from './models.js'
import { taxRate } from './tax.js'

/**
 * Wire payloads for TaxID's flat `/v2` contract.
 *
 * Key order and value formatting match the Python SDK (`to_middleware_sale_payload`)
 * exactly. TaxID hashes the request body bytes under an Idempotency-Key, so a sale
 * first sent by one SDK can be replayed by the other without IDEMPOTENCY_KEY_REUSED.
 */

export interface SaleLinePayload {
  sku: string
  itemNm: string
  itemClsCd: string | null
  taxTyCd: TaxBand
  qty: string
  unitPrice: string
  pkgUnitCd?: string
  qtyUnitCd?: string
  discount?: string
  discountRate?: string
}

export interface SalePayload {
  supplierPin: string
  clientReference: string
  amount: string
  invoiceDate: string
  itemDescription: string
  taxAmount: string
  pmtTyCd: string
  items?: SaleLinePayload[]
  taxBand?: TaxBand
  buyerPin?: string
  buyerName?: string
}

export function toSaleLine(item: ItemDetail): SaleLinePayload {
  const line: SaleLinePayload = {
    sku: item.itemCd,
    itemNm: item.itemNm,
    itemClsCd: item.itemClsCd ?? null,
    taxTyCd: item.taxTyCd,
    qty: item.qty,
    unitPrice: item.uprc,
  }
  if (item.pkgUnitCd) line.pkgUnitCd = item.pkgUnitCd
  if (item.qtyUnitCd) line.qtyUnitCd = item.qtyUnitCd
  if (!isZero(item.dcAmt)) line.discount = item.dcAmt
  else if (!isZero(item.dcRt)) line.discountRate = item.dcRt
  return line
}

/** Python `str[:n]` slices code points, not UTF-16 units. */
function sliceCodePoints(text: string, n: number): string {
  return Array.from(text).slice(0, n).join('')
}

export function toSalePayload(invoice: SaleInvoice): SalePayload {
  validateInvoice(invoice)
  const dt = invoice.confirmDt
  const bands = new Set(invoice.itemList.map((i) => i.taxTyCd))
  const description =
    sliceCodePoints(invoice.itemList.slice(0, 3).map((i) => i.itemNm).join(', '), 200) || 'General supply'

  const payload: SalePayload = {
    supplierPin: invoice.tin,
    clientReference: invoice.invcNo,
    amount: invoice.totAmt,
    invoiceDate: `${dt.slice(0, 4)}-${dt.slice(4, 6)}-${dt.slice(6, 8)}`,
    itemDescription: description,
    taxAmount: invoice.totTaxAmt,
    pmtTyCd: invoice.pmtTyCd ?? '01',
  }

  const discounted = invoice.itemList.some((i) => !isZero(i.dcRt) || !isZero(i.dcAmt))
  const itemised = invoice.itemList.some((i) => Boolean(i.itemClsCd))
  if (bands.size > 1 || discounted || itemised) {
    const missing = invoice.itemList.filter((i) => !i.itemClsCd).map((i) => i.itemCd)
    if (missing.length > 0) {
      const reason = bands.size > 1 ? `mixed-band (${[...bands].sort().join(', ')})` : 'discounted or classified'
      throw new RangeError(
        `SaleInvoice '${invoice.invcNo}' is ${reason} but line(s) ${missing.join(', ')} have no itemClsCd. ` +
          'A commodity classification code is required on every line of an itemised invoice.',
      )
    }
    payload.items = invoice.itemList.map(toSaleLine)
  } else {
    const band = [...bands][0] ?? 'B'
    payload.taxBand = band
    // Flat path: the server books VAT on the receipt total, not summed lines.
    const rate = taxRate(band)
    payload.taxAmount = q2(new D(invoice.totAmt).times(rate).div(new D(1).plus(rate)))
  }

  if (invoice.custPin) {
    payload.buyerPin = invoice.custPin
    payload.buyerName = invoice.custNm ?? 'N/A'
  }
  return payload
}

/** Exact request bytes: compact JSON, UTF-8, non-ASCII unescaped (Python `ensure_ascii=False`). */
export function encodeBody(payload: unknown): string {
  return JSON.stringify(payload)
}
