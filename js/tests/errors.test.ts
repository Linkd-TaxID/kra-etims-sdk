import { describe, expect, it } from 'vitest'
import {
  AmbiguousStateError,
  AuthenticationError,
  AuthorizationError,
  ConflictError,
  CreditNoteConflictError,
  CreditNoteExceedsOriginalError,
  getResponseMetadata,
  IdempotentOutcomeUnresolvedError,
  KRAConnectivityTimeoutError,
  KRADuplicateInvoiceError,
  KRAResultError,
  NotFoundError,
  OSCUUnavailableError,
  RateLimitError,
  RESPONSE_METADATA,
  ServiceUnavailableError,
  TaxIDClient,
  TaxIDError,
  WorkerDeferredError,
  WorkerStoppingError,
  ZReportAlreadyIssuedError,
  calculateItem,
  buildInvoiceTotals,
  type SaleInvoice,
} from '../src/index.js'
import { json, mockClient, SIGNED } from './helpers.js'

const items = [calculateItem('Consulting', 'SRV-001', '5800', 'B')]
const invoice: SaleInvoice = {
  tin: 'A000123456B', bhfId: '00', invcNo: 'INV-0001', confirmDt: '20261207145500', itemList: items,
  ...buildInvoiceTotals(items),
}
const KEY = { idempotencyKey: 'INV-0001' }

async function saleError(response: Response): Promise<TaxIDError> {
  const { client } = mockClient(() => response)
  try {
    await client.submitSale(invoice, KEY)
  } catch (error) {
    expect(error).toBeInstanceOf(TaxIDError)
    return error as TaxIDError
  }
  throw new Error('expected a rejection')
}

async function readError(response: Response): Promise<TaxIDError> {
  const { client } = mockClient(() => response)
  try {
    await client.getSaleStatus(41)
  } catch (error) {
    return error as TaxIDError
  }
  throw new Error('expected a rejection')
}

describe('successful responses', () => {
  it('returns the wire body unchanged with metadata off the wire keys', async () => {
    const { client, calls } = mockClient(() =>
      json(200, SIGNED, { 'X-Request-Id': 'req-1', 'X-TaxID-Environment': 'SANDBOX' }),
    )
    const result = await client.submitSale(invoice, KEY)
    expect(result).toEqual(SIGNED)
    expect(JSON.parse(JSON.stringify(result))).toEqual(SIGNED)
    expect(getResponseMetadata(result)).toEqual({
      httpStatus: 200, requestId: 'req-1', environment: 'SANDBOX', retryAfter: null,
    })
    expect(result[RESPONSE_METADATA].requestId).toBe('req-1')
    const req = calls[0]!
    expect(req.method).toBe('POST')
    expect(req.url.href).toBe('https://taxid.test/v2/etims/sale')
    expect(req.headers['Authorization']).toBe('Bearer test-key')
    expect(req.headers['Content-Type']).toBe('application/json')
  })

  it('accepts a 202 PENDING_SYNC as accepted, not signed', async () => {
    const { client } = mockClient(() => json(202, { purchaseId: 41, status: 'PENDING_SYNC' }))
    const result = await client.submitSale(invoice, KEY)
    expect(result.status).toBe('PENDING_SYNC')
    expect(getResponseMetadata(result)?.httpStatus).toBe(202)
  })

  it('treats KRA success codes, including 001 empty list, as success', async () => {
    for (const resultCd of ['0', '00', '000', '0000', '001']) {
      const { client } = mockClient(() => json(200, { resultCd, data: [] }))
      await expect(client.deviceHealth()).resolves.toMatchObject({ resultCd })
    }
  })
})

describe('outcomes that must never read as success', () => {
  it('SIGNED without receipt evidence is ambiguous on a mutation', async () => {
    const e = await saleError(json(200, { purchaseId: 41, status: 'SIGNED', cuInvoiceNumber: 'X' }))
    expect(e).toBeInstanceOf(AmbiguousStateError)
    expect(e.ambiguous).toBe(true)
    expect(e.idempotencyKey).toBe('INV-0001')
  })

  it('an unknown status or a string purchaseId is ambiguous', async () => {
    expect(await saleError(json(200, { purchaseId: 41, status: 'DONE' }))).toBeInstanceOf(AmbiguousStateError)
    expect(await saleError(json(200, { purchaseId: '41', status: 'SIGNED' }))).toBeInstanceOf(AmbiguousStateError)
  })

  it('a non-JSON 200 on a mutation is ambiguous', async () => {
    const e = await saleError(new Response('<html>ok</html>', { status: 200 }))
    expect(e).toBeInstanceOf(AmbiguousStateError)
  })

  it('a malformed status read is an error but not ambiguous', async () => {
    const e = await readError(json(200, { status: 'SIGNED' }))
    expect(e).not.toBeInstanceOf(AmbiguousStateError)
    expect(e.ambiguous).toBe(false)
  })

  it.each([500, 502, 504])('%i on a mutation is ambiguous; on a read it is unavailable', async (status) => {
    expect(await saleError(json(status, { message: 'boom' }))).toBeInstanceOf(AmbiguousStateError)
    const read = await readError(json(status, { message: 'boom' }))
    expect(read).toBeInstanceOf(ServiceUnavailableError)
    expect(read.ambiguous).toBe(false)
  })
})

describe('503 discrimination', () => {
  it('KRA_CONNECTIVITY_TIMEOUT is the 24-hour ceiling', async () => {
    const e = await readError(json(503, { code: 'KRA_CONNECTIVITY_TIMEOUT' }))
    expect(e).toBeInstanceOf(KRAConnectivityTimeoutError)
  })

  it('oscu_code is OSCU unavailability, ambiguous only on a mutation', async () => {
    const read = await readError(json(503, { oscu_code: '896', title: 'busy' }))
    expect(read).toBeInstanceOf(OSCUUnavailableError)
    expect(read.ambiguous).toBe(false)
    const write = await saleError(json(503, { oscu_code: '896' }))
    expect(write).toBeInstanceOf(OSCUUnavailableError)
    expect(write.ambiguous).toBe(true)
    expect((write as OSCUUnavailableError).oscuCode).toBe('896')
  })

  it('WORKER_STOPPING is retryable with the same key and body', async () => {
    const e = await saleError(json(503, { code: 'WORKER_STOPPING', message: 'draining' }))
    expect(e).toBeInstanceOf(WorkerStoppingError)
    expect(e.retryable).toBe(true)
    expect(e.ambiguous).toBe(false)
    expect(e.requiresReconciliation).toBe(false)
  })

  it('any other 503 on a mutation may follow a commit', async () => {
    const e = await saleError(json(503, { vscu_code: '99' }))
    expect(e).toBeInstanceOf(AmbiguousStateError)
    expect(e.requiresReconciliation).toBe(true)
  })
})

describe('4xx mapping', () => {
  it('401 and 403', async () => {
    expect(await readError(json(401, { message: 'no' }))).toBeInstanceOf(AuthenticationError)
    expect(await readError(json(403, { code: 'SCOPE_DENIED' }))).toBeInstanceOf(AuthorizationError)
    const deferred = await saleError(json(403, { code: 'WORKER_DEFERRED' }))
    expect(deferred).toBeInstanceOf(WorkerDeferredError)
    expect(deferred.retryable).toBe(true)
  })

  it('404 distinguishes TaxID not-found from an edge 404', async () => {
    const own = (await readError(json(404, { status: 'ERROR', code: 'NOT_FOUND', message: 'no sale' }))) as NotFoundError
    expect(own.taxidNotFound).toBe(true)
    const edge = (await readError(new Response('Not Found', { status: 404 }))) as NotFoundError
    expect(edge).toBeInstanceOf(NotFoundError)
    expect(edge.taxidNotFound).toBe(false)
  })

  it('409 unresolved idempotency codes are ambiguous conflicts', async () => {
    for (const code of ['IDEMPOTENT_RESULT_LOOKUP_REQUIRED', 'IDEMPOTENT_IDENTITY_UNAVAILABLE', 'IDEMPOTENCY_SCOPE_UNBOUND']) {
      const e = await saleError(json(409, { code }))
      expect(e).toBeInstanceOf(IdempotentOutcomeUnresolvedError)
      expect(e).toBeInstanceOf(ConflictError)
      expect(e.ambiguous).toBe(true)
      expect(e.code).toBe(code)
    }
  })

  it('409 reads a legacy code from `error`', async () => {
    const { client } = mockClient(() => json(409, { error: 'Z_REPORT_ALREADY_ISSUED' }))
    const e = await client.getZReport('2026-12-07').catch((x) => x)
    expect(e).toBeInstanceOf(ZReportAlreadyIssuedError)
    expect(e.code).toBe('Z_REPORT_ALREADY_ISSUED')
    expect(e.reportDate).toBe('2026-12-07')
  })

  it('425 in flight is unresolved', async () => {
    expect(await saleError(json(425, { code: 'IDEMPOTENT_REQUEST_IN_FLIGHT' }))).toBeInstanceOf(
      IdempotentOutcomeUnresolvedError,
    )
  })

  it('422 key reuse is a conflict', async () => {
    const e = await saleError(json(422, { code: 'IDEMPOTENCY_KEY_REUSED', message: 'different body' }))
    expect(e).toBeInstanceOf(ConflictError)
    expect(e.ambiguous).toBe(false)
  })

  it('credit-note conflicts and over-returns carry their details', async () => {
    const { client } = mockClient((req) =>
      req.headers['Idempotency-Key'] === 'cn-1'
        ? json(409, { code: 'CREDIT_NOTE_EXISTS', existingCreditNoteId: 9, existingCuInvoiceNo: 'SIM01/8 NS' })
        : json(422, { code: 'CREDIT_NOTE_QUANTITY_EXCEEDS_ORIGINAL', originalItemSeq: 1, remainingQuantity: '0.50' }),
    )
    const conflict = await client.issueCreditNote(41, { idempotencyKey: 'cn-1' }).catch((x) => x)
    expect(conflict).toBeInstanceOf(CreditNoteConflictError)
    expect(conflict.existingCreditNoteId).toBe(9)
    const exceeds = await client.issueCreditNote(41, { idempotencyKey: 'cn-2' }).catch((x) => x)
    expect(exceeds).toBeInstanceOf(CreditNoteExceedsOriginalError)
    expect(exceeds.remainingQuantity).toBe('0.50')
  })

  it('429 exposes Retry-After and is not retried', async () => {
    const { client, calls } = mockClient(() => json(429, { message: 'slow down' }, { 'Retry-After': '7' }))
    const e = await client.getSaleStatus(41).catch((x) => x)
    expect(e).toBeInstanceOf(RateLimitError)
    expect(e.retryAfter).toBe('7')
    expect(calls).toHaveLength(1)
  })
})

describe('KRA result codes in 200 bodies', () => {
  it('maps known codes and flags reconciliation on mutations', async () => {
    const e = await saleError(json(200, { resultCd: '994', resultMsg: 'overlap' }))
    expect(e).toBeInstanceOf(KRADuplicateInvoiceError)
    expect(e.resultCd).toBe('994')
    expect(e.requiresReconciliation).toBe(true)
    expect(e.ambiguous).toBe(false)
  })

  it('keeps unknown codes', async () => {
    const { client } = mockClient(() => json(200, { resultCd: 'E99', resultMsg: '??' }))
    const e = await client.deviceHealth().catch((x) => x)
    expect(e).toBeInstanceOf(KRAResultError)
    expect(e.message).toContain('E99')
  })
})

describe('transport failures', () => {
  const failing = (cause: unknown) =>
    new TaxIDClient({ apiKey: 'k', baseUrl: 'https://taxid.test', fetch: (async () => { throw cause }) as typeof fetch })

  it('a refused connection was never sent: retryable', async () => {
    const e = await failing(Object.assign(new TypeError('fetch failed'), { cause: { code: 'ECONNREFUSED' } }))
      .submitSale(invoice, KEY).catch((x) => x)
    expect(e).toBeInstanceOf(ServiceUnavailableError)
    expect(e.retryable).toBe(true)
    expect(e.ambiguous).toBe(false)
  })

  it('a reset or timeout after sending a mutation is ambiguous', async () => {
    for (const cause of [
      Object.assign(new TypeError('fetch failed'), { cause: { code: 'ECONNRESET' } }),
      new DOMException('The operation was aborted due to timeout', 'TimeoutError'),
    ]) {
      const e = await failing(cause).submitSale(invoice, KEY).catch((x) => x)
      expect(e).toBeInstanceOf(AmbiguousStateError)
      expect(e.idempotencyKey).toBe('INV-0001')
    }
  })

  it('the same failure on a read is just unavailable', async () => {
    const e = await failing(new DOMException('timeout', 'TimeoutError')).getSaleStatus(41).catch((x) => x)
    expect(e).toBeInstanceOf(ServiceUnavailableError)
    expect(e.ambiguous).toBe(false)
  })
})

describe('requests', () => {
  it('findSale needs exactly one identity and encodes the query', async () => {
    const { client, calls } = mockClient(() => json(200, { purchaseId: 41, status: 'SIGNED', ...SIGNED }))
    await expect(client.findSale({} as never)).rejects.toThrow(/exactly one/)
    await client.findSale({ operationKey: 'INV 0001/ä' })
    expect(calls[0]!.url.searchParams.get('operationKey')).toBe('INV 0001/ä')
  })

  it('path segments are encoded', async () => {
    const { client, calls } = mockClient(() =>
      json(200, { operationKey: 'a/b', movementId: 1, sarNo: 2, status: 'SYNCED', payloadSha256: 'x', totAmt: '1.00', totTaxAmt: '0' }),
    )
    await client.inspectStockOperation('a/b')
    expect(calls[0]!.url.pathname).toBe('/v2/etims/stock/operations/a%2Fb')
  })

  it('never puts the key in errors or JSON', async () => {
    const client = new TaxIDClient({ apiKey: 'secret-key-123', baseUrl: 'https://taxid.test', fetch: (async () => json(401, {})) as typeof fetch })
    expect(JSON.stringify(client)).not.toContain('secret-key-123')
    const e = await client.deviceStatus().catch((x) => x)
    expect(String(e.message)).not.toContain('secret-key-123')
  })

  it('reads TAXID_API_KEY and TAXID_API_URL', () => {
    process.env['TAXID_API_KEY'] = 'env-key'
    process.env['TAXID_API_URL'] = 'https://ws.taxid.test/'
    try {
      expect(new TaxIDClient().baseUrl).toBe('https://ws.taxid.test')
    } finally {
      delete process.env['TAXID_API_KEY']
      delete process.env['TAXID_API_URL']
    }
    expect(() => new TaxIDClient({ fetch: globalThis.fetch })).toThrow(AuthenticationError)
  })

  it('bulk import sends multipart', async () => {
    const { client, calls } = mockClient(() => json(207, { failed: 1, results: [] }))
    const result = await client.bulkImportItems('sku,itemNm\nA,B\n')
    expect(calls[0]!.body).toBeInstanceOf(FormData)
    expect(result['failed']).toBe(1)
  })
})
