import { createHmac, timingSafeEqual } from 'node:crypto'
import { AuthenticationError } from './errors.js'

/**
 * Inbound webhook verification (server-side, Node). Ported from the Python SDK's
 * `verify_webhook_request` and checked against TaxID's published test vectors.
 *
 *   import { verifyWebhookRequest } from 'taxid-etims/webhooks'
 *   const verified = verifyWebhookRequest(rawBody, req.headers, process.env.TAXID_WEBHOOK_SECRET!)
 *   if (verified.eventId && (await alreadyProcessed(verified.eventId))) return res.sendStatus(200)
 *
 * Always pass the exact request bytes, read before any JSON parsing.
 */

export class WebhookVerificationError extends AuthenticationError {
  override name = 'WebhookVerificationError'
}

export interface VerifiedWebhook {
  signatureVersion: 'v1' | 'legacy'
  /** The v1-authenticated event id; null for legacy signatures. Deduplicate on it. */
  eventId: string | null
}

export interface VerifyOptions {
  /** Refuse legacy-only deliveries. Use it for platform callbacks and once v1 is enabled. */
  requireV1?: boolean
  /** Allowed clock difference in seconds (default 300). */
  toleranceSeconds?: number
  /** Unix seconds (default: the system clock). */
  clock?: () => number
}

export type HeaderBag =
  | Record<string, string | string[] | undefined>
  | Headers
  | Iterable<readonly [string, string]>

const LEGACY_SIGNATURE = /^sha256=[0-9a-f]{64}$/
const V1_SIGNATURE = /^v1=[0-9a-f]{64}$/
const UNIX_SECONDS = /^(?:0|[1-9][0-9]{0,18})$/
const EVENT_ID = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/
const LEGACY_HEADER = 'x-tiaas-signature'
const SIGNATURE_HEADER = 'x-taxid-signature'
const TIMESTAMP_HEADER = 'x-taxid-timestamp'
const EVENT_ID_HEADER = 'x-taxid-event-id'
const SIGNING_HEADERS = new Set([LEGACY_HEADER, SIGNATURE_HEADER, TIMESTAMP_HEADER, EVENT_ID_HEADER])
const BASE64 = /^(?:[A-Za-z0-9+/]{4})*(?:[A-Za-z0-9+/]{2}==|[A-Za-z0-9+/]{3}=)?$/

type Bytes = Uint8Array | string

function bytes(body: Bytes): Buffer {
  return typeof body === 'string' ? Buffer.from(body, 'utf8') : Buffer.from(body.buffer, body.byteOffset, body.byteLength)
}

function decodeSecret(secretBase64: string): Buffer | null {
  if (typeof secretBase64 !== 'string' || !BASE64.test(secretBase64)) return null
  const key = Buffer.from(secretBase64, 'base64')
  return key.length === 32 ? key : null
}

function equalHex(expected: string, actual: string): boolean {
  const a = Buffer.from(expected, 'ascii')
  const b = Buffer.from(actual, 'ascii')
  return a.length === b.length && timingSafeEqual(a, b)
}

function entries(headers: HeaderBag): Array<[string, string]> {
  if (typeof Headers !== 'undefined' && headers instanceof Headers) return [...headers.entries()]
  // Maps and arrays of pairs are iterable; plain objects (Node's req.headers) are not.
  if (typeof (headers as Partial<Iterable<unknown>>)[Symbol.iterator] === 'function') {
    return [...(headers as Iterable<readonly [string, string]>)].map(([k, v]) => [k, v])
  }
  const out: Array<[string, string]> = []
  for (const [name, value] of Object.entries(headers as Record<string, string | string[] | undefined>)) {
    if (value === undefined) continue
    if (Array.isArray(value)) {
      if (SIGNING_HEADERS.has(name.toLowerCase()) && value.length !== 1) {
        throw new WebhookVerificationError('Repeated webhook signing header')
      }
      for (const v of value) out.push([name, v])
    } else {
      out.push([name, value])
    }
  }
  return out
}

function signingHeaders(headers: HeaderBag): Map<string, string> {
  const normalized = new Map<string, string>()
  for (const [rawName, value] of entries(headers)) {
    const name = rawName.toLowerCase()
    if (!SIGNING_HEADERS.has(name)) continue
    // Fetch's Headers joins repeats with ", "; Node joins some with ",". Refuse both.
    if (normalized.has(name) || value.includes(',')) throw new WebhookVerificationError('Repeated webhook signing header')
    normalized.set(name, value)
  }
  return normalized
}

/** Verify the legacy `X-TIaaS-Signature: sha256=<hex>` header over the exact request bytes. */
export function verifyWebhookSignature(rawBody: Bytes, signature: string | null | undefined, secretBase64: string): boolean {
  if (typeof signature !== 'string' || !LEGACY_SIGNATURE.test(signature)) return false
  const key = decodeSecret(secretBase64)
  if (key === null) return false
  const expected = createHmac('sha256', key).update(bytes(rawBody)).digest('hex')
  return equalHex(expected, signature.slice(7))
}

/**
 * Authenticate an inbound webhook over its original request bytes.
 *
 * Header names are case-insensitive. Any v1 signature or timestamp header requires
 * all three v1 headers and a valid v1 signature, even if the legacy one matches.
 * Throws WebhookVerificationError on a missing, invalid or stale signature.
 */
export function verifyWebhookRequest(
  rawBody: Bytes,
  headers: HeaderBag,
  secretBase64: string,
  options: VerifyOptions = {},
): VerifiedWebhook {
  const signing = signingHeaders(headers)
  if (!options.requireV1 && !signing.has(SIGNATURE_HEADER) && !signing.has(TIMESTAMP_HEADER)) {
    if (!verifyWebhookSignature(rawBody, signing.get(LEGACY_HEADER), secretBase64)) {
      throw new WebhookVerificationError('Invalid or missing legacy webhook signature')
    }
    return { signatureVersion: 'legacy', eventId: null }
  }
  const signature = signing.get(SIGNATURE_HEADER)
  const timestamp = signing.get(TIMESTAMP_HEADER)
  const eventId = signing.get(EVENT_ID_HEADER)
  if (!signature || !timestamp || !eventId) throw new WebhookVerificationError('Missing v1 webhook signing header')
  if (!V1_SIGNATURE.test(signature) || !UNIX_SECONDS.test(timestamp) || !EVENT_ID.test(eventId)) {
    throw new WebhookVerificationError('Malformed v1 webhook signing header')
  }
  const tolerance = options.toleranceSeconds ?? 300
  if (!Number.isFinite(tolerance) || tolerance < 0) {
    throw new RangeError('Webhook timestamp tolerance must be finite and nonnegative')
  }
  const now = (options.clock ?? (() => Date.now() / 1000))()
  if (!Number.isFinite(now)) throw new RangeError('Webhook clock must return finite Unix seconds')
  // BigInt keeps 19-digit timestamps exact; the difference is small enough for Number.
  if (Math.abs(now - Number(BigInt(timestamp))) > tolerance) {
    throw new WebhookVerificationError('Webhook timestamp is outside the allowed tolerance')
  }
  const key = decodeSecret(secretBase64)
  if (key === null) throw new WebhookVerificationError('Invalid webhook signing secret')
  const expected = createHmac('sha256', key)
    .update(Buffer.from(`${timestamp}.${eventId}.`, 'ascii'))
    .update(bytes(rawBody))
    .digest('hex')
  if (!equalHex(expected, signature.slice(3))) throw new WebhookVerificationError('Invalid v1 webhook signature')
  return { signatureVersion: 'v1', eventId }
}
