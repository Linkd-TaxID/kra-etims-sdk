import { TaxIDClient } from '../src/index.js'

export interface Captured {
  method: string
  url: URL
  headers: Record<string, string>
  body: string | FormData | undefined
}

export type Responder = (req: Captured) => Response | Promise<Response>

export function json(status: number, body: unknown, headers: Record<string, string> = {}): Response {
  return new Response(typeof body === 'string' ? body : JSON.stringify(body), {
    status,
    headers: { 'Content-Type': 'application/json', ...headers },
  })
}

export function mockClient(responder: Responder = () => json(200, {})) {
  const calls: Captured[] = []
  const fetchImpl = (async (input: string | URL | Request, init?: RequestInit) => {
    const headers = Object.fromEntries(Object.entries((init?.headers ?? {}) as Record<string, string>))
    const req: Captured = {
      method: init?.method ?? 'GET',
      url: new URL(String(input)),
      headers,
      body: init?.body as string | FormData | undefined,
    }
    calls.push(req)
    return responder(req)
  }) as typeof fetch
  const client = new TaxIDClient({ apiKey: 'test-key', baseUrl: 'https://taxid.test/', fetch: fetchImpl })
  return { client, calls, fetchImpl }
}

export const SIGNED = {
  purchaseId: 41,
  status: 'SIGNED',
  clientReference: 'INV-0001',
  cuInvoiceNumber: 'SIM01/7 NS',
  sdcId: 'KRACU0100000001',
  receiptSignature: 'V249-J39C-FJ48-HE2W',
  kraQrPayload: '20261207#145500#KRACU0100000001#7#internal#V249J39CFJ48HE2W',
  vscuTimestamp: '20261207145501',
}
