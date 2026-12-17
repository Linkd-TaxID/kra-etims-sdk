import { createHmac } from 'node:crypto'
import { readFileSync } from 'node:fs'
import { describe, expect, it } from 'vitest'
import { verifyWebhookRequest, verifyWebhookSignature, WebhookVerificationError } from '../src/webhooks.js'
import { AuthenticationError } from '../src/index.js'

/** TaxID's published vectors (taxID src/test/resources/webhook-signatures.json), synthetic keys. */
interface Vector {
  secretBase64: string
  bodyBase64: string
  headers: Record<string, string>
}
const vectors: Vector[] = JSON.parse(readFileSync(new URL('./fixtures/webhook-signatures.json', import.meta.url), 'utf8'))
const body = (v: Vector) => Buffer.from(v.bodyBase64, 'base64')
const at = (v: Vector) => () => Number(v.headers['X-TaxID-Timestamp'])
const legacyOnly = (v: Vector) => ({ 'X-TIaaS-Signature': v.headers['X-TIaaS-Signature'] })

describe('TaxID webhook test vectors', () => {
  it.each(vectors.map((v, i) => [i, v] as const))('vector %i verifies as v1 with its event id', (_, v) => {
    const result = verifyWebhookRequest(body(v), v.headers, v.secretBase64, { clock: at(v), requireV1: true })
    expect(result).toEqual({ signatureVersion: 'v1', eventId: v.headers['X-TaxID-Event-Id'] })
  })

  it.each(vectors.map((v, i) => [i, v] as const))('vector %i legacy signature verifies alone', (_, v) => {
    expect(verifyWebhookSignature(body(v), v.headers['X-TIaaS-Signature'], v.secretBase64)).toBe(true)
    expect(verifyWebhookRequest(body(v), legacyOnly(v), v.secretBase64)).toEqual({ signatureVersion: 'legacy', eventId: null })
  })

  it('accepts lower-case names, a Headers object, a Map and a string body', () => {
    const v = vectors[1]!
    const lower = Object.fromEntries(Object.entries(v.headers).map(([k, val]) => [k.toLowerCase(), val]))
    expect(verifyWebhookRequest(body(v), lower, v.secretBase64, { clock: at(v) }).signatureVersion).toBe('v1')
    expect(verifyWebhookRequest(body(v), new Headers(v.headers), v.secretBase64, { clock: at(v) }).signatureVersion).toBe('v1')
    expect(verifyWebhookRequest(body(v), new Map(Object.entries(v.headers)), v.secretBase64, { clock: at(v) }).signatureVersion).toBe('v1')
    expect(verifyWebhookRequest(body(v).toString('utf8'), v.headers, v.secretBase64, { clock: at(v) }).signatureVersion).toBe('v1')
  })
})

describe('rejections', () => {
  const v = vectors[0]!
  const reject = (fn: () => unknown, message: RegExp) => {
    let caught: unknown
    try { fn() } catch (e) { caught = e }
    expect(caught).toBeInstanceOf(WebhookVerificationError)
    expect(caught).toBeInstanceOf(AuthenticationError)
    expect(String((caught as Error).message)).toMatch(message)
  }

  it('a changed byte fails both signatures', () => {
    const tampered = Buffer.from(body(v))
    tampered[tampered.length - 2] ^= 1
    reject(() => verifyWebhookRequest(tampered, v.headers, v.secretBase64, { clock: at(v) }), /Invalid v1/)
    reject(() => verifyWebhookRequest(tampered, legacyOnly(v), v.secretBase64), /legacy/)
  })

  it('a stale or future timestamp fails; the boundary passes', () => {
    const t = Number(v.headers['X-TaxID-Timestamp'])
    reject(() => verifyWebhookRequest(body(v), v.headers, v.secretBase64, { clock: () => t + 301 }), /tolerance/)
    reject(() => verifyWebhookRequest(body(v), v.headers, v.secretBase64, { clock: () => t - 301 }), /tolerance/)
    expect(verifyWebhookRequest(body(v), v.headers, v.secretBase64, { clock: () => t + 300 }).eventId).toBe(v.headers['X-TaxID-Event-Id'])
  })

  it('a present but invalid v1 fails even when the legacy signature matches', () => {
    const headers = { ...v.headers, 'X-TaxID-Signature': `v1=${'0'.repeat(64)}` }
    reject(() => verifyWebhookRequest(body(v), headers, v.secretBase64, { clock: at(v) }), /Invalid v1/)
  })

  it('incomplete or malformed v1 headers fail', () => {
    const { ['X-TaxID-Event-Id']: _, ...noEvent } = v.headers
    reject(() => verifyWebhookRequest(body(v), noEvent, v.secretBase64, { clock: at(v) }), /Missing v1/)
    reject(() => verifyWebhookRequest(body(v), { ...v.headers, 'X-TaxID-Timestamp': '01796600000' }, v.secretBase64, { clock: at(v) }), /Malformed/)
    reject(() => verifyWebhookRequest(body(v), { ...v.headers, 'X-TaxID-Event-Id': v.headers['X-TaxID-Event-Id']!.toUpperCase() }, v.secretBase64, { clock: at(v) }), /Malformed/)
  })

  it('requireV1 refuses a legacy-only delivery', () => {
    reject(() => verifyWebhookRequest(body(v), legacyOnly(v), v.secretBase64, { requireV1: true }), /Missing v1/)
  })

  it('repeated signing headers are refused', () => {
    reject(() => verifyWebhookRequest(body(v), { 'x-tiaas-signature': [v.headers['X-TIaaS-Signature']!, 'sha256=00'] }, v.secretBase64), /Repeated/)
    reject(() => verifyWebhookRequest(body(v), [['X-TIaaS-Signature', 'a'], ['x-tiaas-signature', 'b']], v.secretBase64), /Repeated/)
    const joined = new Headers(v.headers)
    joined.append('X-TaxID-Signature', 'v1=' + '1'.repeat(64))
    reject(() => verifyWebhookRequest(body(v), joined, v.secretBase64, { clock: at(v) }), /Repeated/)
  })

  it('a secret that is not 32 bytes of Base64 fails closed', () => {
    reject(() => verifyWebhookRequest(body(v), v.headers, 'not-base64!', { clock: at(v) }), /secret/)
    reject(() => verifyWebhookRequest(body(v), v.headers, Buffer.alloc(16).toString('base64'), { clock: at(v) }), /secret/)
    expect(verifyWebhookSignature(body(v), v.headers['X-TIaaS-Signature'], Buffer.alloc(16).toString('base64'))).toBe(false)
  })

  it('the v1 message is timestamp.eventId.body, keyed by the decoded secret', () => {
    const key = Buffer.from(v.secretBase64, 'base64')
    const mac = createHmac('sha256', key)
      .update(`${v.headers['X-TaxID-Timestamp']}.${v.headers['X-TaxID-Event-Id']}.`)
      .update(body(v)).digest('hex')
    expect(`v1=${mac}`).toBe(v.headers['X-TaxID-Signature'])
  })

  it('bad tolerance or clock values are programmer errors, not verification failures', () => {
    expect(() => verifyWebhookRequest(body(v), v.headers, v.secretBase64, { toleranceSeconds: -1, clock: at(v) })).toThrow(RangeError)
    expect(() => verifyWebhookRequest(body(v), v.headers, v.secretBase64, { clock: () => Number.NaN })).toThrow(RangeError)
  })
})
