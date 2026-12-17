import BigFactory from 'big.js'

/**
 * Isolated big.js constructor: 40 decimal places for division, ROUND_HALF_UP
 * (KRA-mandated, and what the Python SDK's `Decimal.quantize` uses).
 */
export const D = BigFactory()
export type BigValue = InstanceType<typeof D>
D.DP = 40
D.RM = 1

/** A decimal value. Strings keep their scale; numbers must be integers. */
export type DecimalInput = string | number

const DECIMAL_RE = /^-?(\d+\.?\d*|\.\d+)$/

/**
 * Normalise a decimal the way Python's `str(Decimal(str(x)))` does for plain
 * notation: the written scale is kept ("1.50" stays "1.50"), leading zeros go.
 * Byte parity matters: TaxID hashes the request body for idempotency.
 */
export function decimalString(value: DecimalInput, field = 'value', allowFraction = true): string {
  let raw: string
  if (typeof value === 'number') {
    if (!Number.isFinite(value)) throw new TypeError(`${field} must be finite`)
    if (!allowFraction && !Number.isInteger(value)) {
      throw new TypeError(
        `${field}: fractional number ${value} is not accepted for money or quantity; pass a string such as "300.30"`,
      )
    }
    raw = String(value)
    if (/e/i.test(raw)) throw new TypeError(`${field}: ${raw} is outside plain decimal notation`)
  } else if (typeof value === 'string') {
    raw = value.trim()
  } else {
    throw new TypeError(`${field} must be a decimal string or number`)
  }
  if (!DECIMAL_RE.test(raw)) throw new TypeError(`${field}: '${raw}' is not a plain decimal`)
  const negative = raw.startsWith('-')
  const unsigned = negative ? raw.slice(1) : raw
  const [intPart = '', fracPart = ''] = unsigned.split('.')
  const int = intPart.replace(/^0+(?=\d)/, '') || '0'
  return (negative ? '-' : '') + (fracPart ? `${int}.${fracPart}` : int)
}

export function big(value: DecimalInput, field?: string): BigValue {
  return new D(decimalString(value, field))
}

/** Quantize to 2 places, ROUND_HALF_UP. */
export function q2(value: BigValue): string {
  return value.toFixed(2, 1)
}

/** Quantize quantity to 4 places, ROUND_HALF_UP. */
export function q4(value: BigValue): string {
  return value.toFixed(4, 1)
}

export function isZero(value: string): boolean {
  return new D(value).eq(0)
}
