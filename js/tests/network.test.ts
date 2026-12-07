import { createServer, type Server } from 'node:http'
import type { AddressInfo } from 'node:net'
import { afterAll, beforeAll, describe, expect, it } from 'vitest'
import {
  AmbiguousStateError,
  PlatformSessions,
  ServiceUnavailableError,
  TaxIDClient,
  TaxIDError,
  buildInvoiceTotals,
  calculateItem,
  type SaleInvoice,
} from '../src/index.js'
import { SIGNED } from './helpers.js'

/** Real sockets, real fetch: no mocked transport. */
let server: Server
let base = ''
const seen: { method: string; url: string; headers: Record<string, unknown>; body: string }[] = []
let mints = 0

beforeAll(async () => {
  server = createServer((req, res) => {
    let body = ''
    req.on('data', (c) => (body += c))
    req.on('end', () => {
      seen.push({ method: req.method!, url: req.url!, headers: req.headers, body })
      const send = (status: number, payload: unknown) => {
        res.writeHead(status, { 'Content-Type': 'application/json', 'X-Request-Id': `req-${seen.length}` })
        res.end(JSON.stringify(payload))
      }
      if (req.url === '/v2/etims/sale' && req.headers['idempotency-key'] === 'HANG') return // never answers
      if (req.url === '/v2/etims/sale') return send(200, SIGNED)
      if (req.url === '/v2/platform/branch-sessions') {
        mints += 1
        const r = JSON.parse(body)
        return send(200, {
          accessToken: `branch-token-${mints}`,
          expiresAt: new Date(Date.now() + 900_000).toISOString(),
          capabilityId: 100 + mints,
          grantId: r.grantId,
          environment: 'SANDBOX',
          scopes: r.scopes,
        })
      }
      if (req.url?.startsWith('/v2/platform/branch-sessions/')) return send(200, {})
      send(404, { status: 'ERROR', code: 'NOT_FOUND', message: 'nothing here' })
    })
  })
  await new Promise<void>((r) => server.listen(0, '127.0.0.1', r))
  base = `http://127.0.0.1:${(server.address() as AddressInfo).port}`
})

afterAll(async () => {
  server.closeAllConnections()
  await new Promise((r) => server.close(r))
})

const items = [calculateItem('Consulting', 'SRV-001', '5800', 'B')]
const invoice: SaleInvoice = {
  tin: 'A000123456B', bhfId: '00', invcNo: 'INV-0001', confirmDt: '20261207145500', itemList: items,
  ...buildInvoiceTotals(items),
}

describe('over a real socket', () => {
  it('signs a sale and sends the exact headers', async () => {
    const client = new TaxIDClient({ apiKey: 'k1', baseUrl: base })
    const result = await client.submitSale(invoice, { idempotencyKey: 'INV-0001' })
    expect(result.cuInvoiceNumber).toBe('SIM01/7 NS')
    const req = seen.at(-1)!
    expect(req.headers['authorization']).toBe('Bearer k1')
    expect(req.headers['idempotency-key']).toBe('INV-0001')
    expect(req.headers['content-type']).toBe('application/json')
    expect(req.body).toBe(
      '{"supplierPin":"A000123456B","clientReference":"INV-0001","amount":"5800.00","invoiceDate":"2026-12-07",' +
        '"itemDescription":"Consulting","taxAmount":"800.00","pmtTyCd":"01","taxBand":"B"}',
    )
  })

  it('a server that accepts the sale and never answers is ambiguous, keeping the key', async () => {
    const client = new TaxIDClient({ apiKey: 'k1', baseUrl: base, timeoutMs: 300 })
    const e = await client.submitSale(invoice, { idempotencyKey: 'HANG' }).catch((x) => x)
    expect(e).toBeInstanceOf(AmbiguousStateError)
    expect(e.idempotencyKey).toBe('HANG')
    expect(e.requiresReconciliation).toBe(true)
  })

  it('a closed port is "not sent" and retryable', async () => {
    const closed = createServer()
    await new Promise<void>((r) => closed.listen(0, '127.0.0.1', r))
    const port = (closed.address() as AddressInfo).port
    await new Promise((r) => closed.close(r))
    const client = new TaxIDClient({ apiKey: 'k1', baseUrl: `http://127.0.0.1:${port}` })
    const e = await client.submitSale(invoice, { idempotencyKey: 'INV-0001' }).catch((x) => x)
    expect(e).toBeInstanceOf(ServiceUnavailableError)
    expect(e.retryable).toBe(true)
    expect(e.ambiguous).toBe(false)
  })
})

describe('PlatformSessions', () => {
  it('mints once, caches, and uses the capability (not the platform secret) for fiscal calls', async () => {
    const sessions = new PlatformSessions('platform-secret', { baseUrl: base })
    const request = { grantId: 42, environment: 'SANDBOX' as const, scopes: new Set(['sale:create']) }
    const before = mints
    const [a, b] = await Promise.all([sessions.session(request), sessions.session(request)])
    expect(mints - before).toBe(1)
    expect(a.accessToken).toBe(b.accessToken)
    const mintReq = seen.find((r) => r.url === '/v2/platform/branch-sessions')!
    expect(mintReq.headers['authorization']).toBe('Bearer platform-secret')
    expect(JSON.parse(mintReq.body)).toEqual({ grantId: 42, scopes: ['sale:create'], ttlSeconds: 900 })

    const branch = await sessions.branchClient(request)
    await branch.submitSale(invoice, { idempotencyKey: 'INV-0002' })
    expect(seen.at(-1)!.headers['authorization']).toBe(`Bearer ${a.accessToken}`)
    expect(mints - before).toBe(1)

    await sessions.revoke(a.capabilityId)
    expect(seen.at(-1)!.url).toBe(`/v2/platform/branch-sessions/${a.capabilityId}/revoke`)
    await sessions.session(request)
    expect(mints - before).toBe(2)
  })

  it('refuses a session for different scopes than requested', async () => {
    const sessions = new PlatformSessions('platform-secret', {
      baseUrl: base,
      fetch: (async () =>
        new Response(JSON.stringify({
          accessToken: 't', expiresAt: new Date(Date.now() + 900_000).toISOString(), capabilityId: 1, grantId: 42,
          environment: 'SANDBOX', scopes: ['sale:create', 'stock:create'],
        }), { status: 200 })) as typeof fetch,
    })
    await expect(
      sessions.session({ grantId: 42, environment: 'SANDBOX', scopes: new Set(['sale:create']) }),
    ).rejects.toBeInstanceOf(TaxIDError)
    await expect(sessions.session({ grantId: 0, environment: 'SANDBOX', scopes: new Set(['x']) })).rejects.toThrow(/grant/)
  })
})
