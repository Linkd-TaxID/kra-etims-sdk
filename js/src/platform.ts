import { TaxIDClient, type TaxIDClientOptions } from './client.js'
import { AuthenticationError, TaxIDError } from './errors.js'
import type { Scope } from './models.js'

export type Environment = 'SANDBOX' | 'PRODUCTION'

export interface BranchSession {
  accessToken: string
  expiresAt: Date
  capabilityId: number
  grantId: number
  environment: Environment
  scopes: ReadonlySet<string>
}

export interface SessionRequest {
  grantId: number
  environment: Environment
  /**
   * Explicit, non-empty, e.g. new Set(['sale:create']). TaxID would default an omitted list
   * to every scope on the grant; the SDK always asks for the least it needs.
   * Unknown strings are allowed so newer TaxID scopes need no SDK release.
   */
  scopes: ReadonlySet<Scope | (string & {})>
}

// TaxID accepts 60 to platform.capability.max-ttl-seconds (default 900).
const TTL_SECONDS = 900
const REFRESH_MARGIN_MS = 30_000

/**
 * For platforms acting for many merchants (POS vendors, marketplaces). The platform
 * credential only mints and revokes branch capabilities; fiscal calls use the
 * short-lived capability. Capabilities are cached while more than 30 s remain.
 *
 *   const sessions = new PlatformSessions(process.env.TAXID_PLATFORM_SECRET!, { baseUrl })
 *   const branch = await sessions.branchClient({ grantId: 42, environment: 'SANDBOX', scopes: new Set(['sale:create']) })
 *   await branch.submitSale(invoice, { idempotencyKey })
 */
export class PlatformSessions {
  readonly #secret: string
  readonly #baseUrl: string
  readonly #fetch: typeof fetch
  readonly #timeoutMs: number
  readonly #cache = new Map<string, BranchSession>()
  readonly #inflight = new Map<string, Promise<BranchSession>>()

  constructor(platformSecret: string, options: Omit<TaxIDClientOptions, 'apiKey'> & { baseUrl: string }) {
    if (!platformSecret || !options?.baseUrl) throw new RangeError('Explicit platform credential and TaxID URL required')
    this.#secret = platformSecret
    this.#baseUrl = options.baseUrl.replace(/\/+$/, '')
    this.#fetch = options.fetch ?? globalThis.fetch
    this.#timeoutMs = options.timeoutMs ?? 30_000
  }

  async session(request: SessionRequest): Promise<BranchSession> {
    const key = selectionKey(request)
    const cached = this.#cache.get(key)
    if (cached && cached.expiresAt.getTime() > Date.now() + REFRESH_MARGIN_MS) return copy(cached)
    this.#cache.delete(key)
    let pending = this.#inflight.get(key)
    if (!pending) {
      pending = this.#mint(request).finally(() => this.#inflight.delete(key))
      this.#inflight.set(key, pending)
    }
    const session = await pending
    this.#cache.set(key, session)
    return copy(session)
  }

  /** A TaxIDClient bound to a fresh or cached branch capability. Reacquire for later work. */
  async branchClient(request: SessionRequest): Promise<TaxIDClient> {
    const capability = await this.session(request)
    return new TaxIDClient({
      apiKey: capability.accessToken,
      baseUrl: this.#baseUrl,
      fetch: this.#fetch,
      timeoutMs: this.#timeoutMs,
    })
  }

  async revoke(capabilityId: number): Promise<void> {
    if (!Number.isSafeInteger(capabilityId) || capabilityId < 1) throw new RangeError('Positive capability ID required')
    for (const [k, v] of this.#cache) if (v.capabilityId === capabilityId) this.#cache.delete(k)
    const response = await this.#post(`/v2/platform/branch-sessions/${capabilityId}/revoke`)
    if (!response.ok) throw await httpError(response, 'Revocation failed; retry the same capability ID')
  }

  async #mint(request: SessionRequest): Promise<BranchSession> {
    const response = await this.#post('/v2/platform/branch-sessions', {
      grantId: request.grantId,
      scopes: [...request.scopes].sort(),
      ttlSeconds: TTL_SECONDS,
    })
    if (!response.ok) throw await httpError(response, 'Branch session request failed')
    const body = (await response.json()) as Record<string, unknown>
    const expiresAt = typeof body['expiresAt'] === 'string' ? new Date(body['expiresAt']) : new Date(NaN)
    const session: BranchSession = {
      accessToken: String(body['accessToken'] ?? ''),
      expiresAt,
      capabilityId: Number(body['capabilityId']),
      grantId: Number(body['grantId']),
      environment: body['environment'] as Environment,
      scopes: new Set(Array.isArray(body['scopes']) ? (body['scopes'] as string[]) : []),
    }
    if (!session.accessToken) throw new TaxIDError('Branch session response has no access token')
    if (typeof body['expiresAt'] !== 'string' || !/(Z|[+-]\d{2}:?\d{2})$/.test(body['expiresAt'])) {
      throw new TaxIDError('Session expiry requires a time zone')
    }
    if (
      session.grantId !== request.grantId ||
      session.environment !== request.environment ||
      !sameSet(session.scopes, request.scopes)
    ) {
      throw new TaxIDError('Session does not match the requested grant, environment and scopes')
    }
    if (!(session.expiresAt.getTime() > Date.now() + REFRESH_MARGIN_MS)) throw new TaxIDError('Session expiry is too close')
    return session
  }

  #post(path: string, json?: unknown): Promise<Response> {
    return this.#fetch(`${this.#baseUrl}${path}`, {
      method: 'POST',
      headers: {
        Authorization: `Bearer ${this.#secret}`,
        ...(json !== undefined ? { 'Content-Type': 'application/json' } : {}),
      },
      ...(json !== undefined ? { body: JSON.stringify(json) } : {}),
      signal: AbortSignal.timeout(this.#timeoutMs),
    })
  }
}

function selectionKey({ grantId, environment, scopes }: SessionRequest): string {
  if (!Number.isSafeInteger(grantId) || grantId < 1) throw new RangeError('Positive operator-issued grant ID required')
  if (environment !== 'SANDBOX' && environment !== 'PRODUCTION') throw new RangeError('Explicit environment required')
  if (!(scopes instanceof Set) || scopes.size === 0 || [...scopes].some((s) => typeof s !== 'string' || !s.trim())) {
    throw new RangeError('Scopes must be an explicit non-empty Set')
  }
  return JSON.stringify([grantId, environment, [...scopes].sort()])
}

function sameSet(a: ReadonlySet<string>, b: ReadonlySet<string>): boolean {
  return a.size === b.size && [...a].every((x) => b.has(x))
}

function copy(s: BranchSession): BranchSession {
  return { ...s, expiresAt: new Date(s.expiresAt), scopes: new Set(s.scopes) }
}

async function httpError(response: Response, message: string): Promise<TaxIDError> {
  const detail = (await response.text().catch(() => '')).slice(0, 200)
  const ErrorClass = response.status === 401 ? AuthenticationError : TaxIDError
  const error = new ErrorClass(`${message} (HTTP ${response.status}): ${detail}`)
  error.httpStatus = response.status
  return error
}
