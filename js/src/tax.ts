import { D, decimalString, q2, q4, type DecimalInput } from './decimal.js'
import { itemDetail, TAX_BANDS, type ItemDetail, type TaxBand } from './models.js'

/**
 * Default band rates (historical KRA v2.0 code table). Override per call, or
 * process-wide with ETIMS_TAX_RATE_A … ETIMS_TAX_RATE_E, as in the Python SDK.
 */
export const DEFAULT_TAX_RATES: Readonly<Record<TaxBand, string>> = {
  A: '0.00',
  B: '0.16',
  C: '0.00',
  D: '0.00',
  E: '0.08',
}

function envRate(band: TaxBand): string | undefined {
  const env = (globalThis as { process?: { env?: Record<string, string | undefined> } }).process?.env
  const raw = env?.[`ETIMS_TAX_RATE_${band}`]?.trim()
  return raw ? raw : undefined
}

export function taxRate(band: TaxBand, rates?: Partial<Record<TaxBand, DecimalInput>>): InstanceType<typeof D> {
  if (!TAX_BANDS.includes(band)) throw new RangeError(`Unknown tax_band '${band}'. Must be one of: A, B, C, D, E.`)
  const override = rates?.[band]
  return new D(decimalString(override ?? envRate(band) ?? DEFAULT_TAX_RATES[band], `rate ${band}`))
}

export interface CalculateItemOptions {
  qty?: DecimalInput
  /** Price includes VAT (default, typical for POS). */
  priceIsInclusive?: boolean
  pkgUnitCd?: string
  qtyUnitCd?: string
  /** Line discount amount in KES, off qty × price (VAT-inclusive). */
  discount?: DecimalInput
  /** Line discount percentage. Use `discount` or `discountRate`, not both. */
  discountRate?: DecimalInput
  itemClsCd?: string
  rates?: Partial<Record<TaxBand, DecimalInput>>
}

/**
 * Build a validated line from a unit price and band. VAT is split from the line
 * total (never unit VAT × qty), exactly as the TaxID server checks it.
 *
 * calculateItem('Laptop', 'SKU1', '5800', 'B') → taxblAmt 5000.00, taxAmt 800.00
 */
export function calculateItem(
  name: string,
  itemCode: string,
  unitPrice: DecimalInput,
  taxBand: TaxBand,
  options: CalculateItemOptions = {},
): ItemDetail {
  const band = String(taxBand).toUpperCase().trim() as TaxBand
  const rate = taxRate(band, options.rates)
  if (options.discount !== undefined && options.discountRate !== undefined) {
    throw new RangeError('Pass discount or discountRate, not both.')
  }
  const price = new D(q2(new D(decimalString(unitPrice, 'unitPrice'))))
  const quantity = q4(new D(decimalString(options.qty ?? '1', 'qty')))
  const grossUnit = options.priceIsInclusive === false ? q2(price.times(new D(1).plus(rate))) : q2(price)
  const grossAmt = q2(new D(grossUnit).times(quantity))
  const dcRt = options.discountRate !== undefined ? decimalString(options.discountRate, 'discountRate') : '0'
  const dcAmt = options.discount !== undefined
    ? q2(new D(decimalString(options.discount, 'discount')))
    : q2(new D(grossAmt).times(dcRt).div(100))
  const totAmt = q2(new D(grossAmt).minus(dcAmt))
  const taxblAmt = q2(new D(totAmt).div(new D(1).plus(rate)))
  const taxAmt = q2(new D(totAmt).minus(taxblAmt))

  return itemDetail({
    itemCd: itemCode,
    itemNm: name,
    ...(options.itemClsCd !== undefined ? { itemClsCd: options.itemClsCd } : {}),
    pkgUnitCd: options.pkgUnitCd ?? 'NT',
    pkg: quantity,
    qtyUnitCd: options.qtyUnitCd ?? 'U',
    qty: quantity,
    uprc: grossUnit,
    splyAmt: grossAmt,
    dcRt,
    dcAmt,
    totAmt,
    taxTyCd: band,
    taxblAmt,
    taxAmt,
  })
}

export interface InvoiceTotals {
  totItemCnt: number
  totTaxblAmt: string
  totTaxAmt: string
  totAmt: string
}

/**
 * Invoice totals. Any cent of per-line rounding residue goes to the tax total,
 * so totTaxblAmt + totTaxAmt === totAmt always holds.
 */
export function buildInvoiceTotals(items: readonly ItemDetail[]): InvoiceTotals {
  const sum = (pick: (i: ItemDetail) => string) => items.reduce((acc, i) => acc.plus(pick(i)), new D(0))
  const totTaxbl = q2(sum((i) => i.taxblAmt))
  let totTax = q2(sum((i) => i.taxAmt))
  const totAmt = q2(sum((i) => i.totAmt))
  const residual = new D(totAmt).minus(totTaxbl).minus(totTax)
  if (!residual.eq(0)) totTax = q2(new D(totTax).plus(residual))
  return { totItemCnt: items.length, totTaxblAmt: totTaxbl, totTaxAmt: totTax, totAmt }
}
