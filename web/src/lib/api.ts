const TOKEN_KEY = 'agrinest.token'

/** Cache Storage bucket the service worker keeps GET answers in (see public/sw.js). */
export const API_CACHE = 'agrinest-api-v1'
/** Header the service worker adds when it answers from that cache instead of the network. */
const CACHED_AT = 'X-AgriNest-Cached-At'
const TIMEOUT_MS = 20_000

export function getToken(): string | null {
  try { return localStorage.getItem(TOKEN_KEY) } catch { return null }
}

export function setToken(token: string | null) {
  try {
    if (token) localStorage.setItem(TOKEN_KEY, token)
    else localStorage.removeItem(TOKEN_KEY)
  } catch { /* private mode: session lasts until reload */ }
}

/** Drops every cached API answer, so one account never sees another's data offline. */
export function clearApiCache() {
  try { if ('caches' in window) caches.delete(API_CACHE).catch(() => undefined) } catch { /* no Cache Storage */ }
}

export class ApiError extends Error {
  constructor(message: string, public status: number) { super(message) }
  /** True when the request never reached the server: offline, dropped or timed out. */
  get network() { return this.status === 0 || this.status === 408 }
}

/** Bangla-first messages; the API client has no access to the chosen language, so both are shown. */
export const NET_MESSAGES = {
  offline: 'ইন্টারনেট সংযোগ নেই। সংযোগ পরীক্ষা করে আবার চেষ্টা করুন / No internet connection. Check it and try again',
  timeout: 'সার্ভার সাড়া দিতে দেরি করছে। আবার চেষ্টা করুন / The server is taking too long. Try again',
  tooLarge: 'ছবি অনেক বড়। কম ছবি দিয়ে আবার চেষ্টা করুন / The photos are too large. Try with fewer photos',
  tooMany: 'অনেকবার চেষ্টা হয়েছে। একটু পরে আবার চেষ্টা করুন / Too many tries. Wait a moment and try again',
  forbidden: 'এই কাজের অনুমতি আপনার নেই / You are not allowed to do this',
  notFound: 'তথ্যটি পাওয়া যায়নি / Not found',
  server: 'সার্ভারে সমস্যা হয়েছে। একটু পরে আবার চেষ্টা করুন / Something went wrong on the server. Try again soon',
  generic: 'কিছু একটা ভুল হয়েছে। আবার চেষ্টা করুন / Something went wrong. Try again',
} as const

function errorFor(status: number, data: any): ApiError {
  const first = data?.errors ? (Object.values(data.errors)[0] as string[] | undefined)?.[0] : null
  if (first) return new ApiError(first, status)
  const fallback =
    status === 408 || status === 504 ? NET_MESSAGES.timeout
      : status === 413 ? NET_MESSAGES.tooLarge
        : status === 429 ? NET_MESSAGES.tooMany
          : status === 403 ? NET_MESSAGES.forbidden
            : status === 404 ? NET_MESSAGES.notFound
              : status >= 500 ? NET_MESSAGES.server
                : NET_MESSAGES.generic
  // Server text is kept for 4xx (it explains the problem); 5xx text is rarely useful to a farmer.
  return new ApiError(status < 500 && typeof data?.message === 'string' && data.message ? data.message : fallback, status)
}

function onUnauthorized(status: number, hadToken: boolean) {
  if (status === 401 && hadToken) {
    setToken(null)
    clearApiCache()
    window.location.href = '/login'
  }
}

type Opts = { method?: string; body?: unknown; form?: FormData; headers?: Record<string, string>; timeoutMs?: number }

/** Like `api`, but also says when the answer came from the offline cache. */
export async function apiRequest<T = any>(path: string, opts: Opts = {}): Promise<{ data: T; cachedAt: string | null; status: number }> {
  const token = getToken()
  const headers: Record<string, string> = { Accept: 'application/json', ...opts.headers }
  if (token) headers.Authorization = `Bearer ${token}`
  if (opts.body !== undefined) headers['Content-Type'] = 'application/json'

  const abort = new AbortController()
  const timer = setTimeout(() => abort.abort(), opts.timeoutMs ?? TIMEOUT_MS)
  let res: Response
  try {
    res = await fetch(`/api${path}`, {
      method: opts.method ?? (opts.body !== undefined || opts.form ? 'POST' : 'GET'),
      headers,
      body: opts.form ?? (opts.body !== undefined ? JSON.stringify(opts.body) : undefined),
      signal: abort.signal,
    })
  } catch {
    throw abort.signal.aborted ? new ApiError(NET_MESSAGES.timeout, 408) : new ApiError(NET_MESSAGES.offline, 0)
  } finally {
    clearTimeout(timer)
  }

  const data = await res.json().catch(() => null)
  onUnauthorized(res.status, !!token)
  if (!res.ok) throw errorFor(res.status, data)
  return { data: data as T, cachedAt: res.headers.get(CACHED_AT), status: res.status }
}

export async function api<T = any>(path: string, opts: Opts = {}): Promise<T> {
  return (await apiRequest<T>(path, opts)).data
}

/**
 * POSTs a form with upload progress (fetch cannot report it). The same `idempotencyKey`
 * must be sent on every retry of one attempt, so the server never stores it twice.
 */
export function upload<T = any>(path: string, form: FormData, opts: { idempotencyKey?: string; onProgress?: (sent: number, total: number) => void; signal?: AbortSignal } = {}): Promise<{ data: T; status: number }> {
  return new Promise((resolve, reject) => {
    const token = getToken()
    const xhr = new XMLHttpRequest()
    xhr.open('POST', `/api${path}`)
    xhr.setRequestHeader('Accept', 'application/json')
    if (token) xhr.setRequestHeader('Authorization', `Bearer ${token}`)
    if (opts.idempotencyKey) xhr.setRequestHeader('Idempotency-Key', opts.idempotencyKey)
    // Long enough for a few compressed photos on slow 3G, short enough not to hang forever.
    xhr.timeout = 180_000
    xhr.upload.onprogress = (e) => { if (e.lengthComputable) opts.onProgress?.(e.loaded, e.total) }
    xhr.onload = () => {
      let data: any = null
      try { data = JSON.parse(xhr.responseText) } catch { /* not JSON */ }
      onUnauthorized(xhr.status, !!token)
      if (xhr.status >= 200 && xhr.status < 300) resolve({ data: data as T, status: xhr.status })
      else reject(errorFor(xhr.status, data))
    }
    xhr.onerror = () => reject(new ApiError(NET_MESSAGES.offline, 0))
    xhr.ontimeout = () => reject(new ApiError(NET_MESSAGES.timeout, 408))
    xhr.onabort = () => reject(new ApiError(NET_MESSAGES.offline, 0))
    opts.signal?.addEventListener('abort', () => xhr.abort())
    xhr.send(form)
  })
}

/** A random UUID, also on plain-http hosts where `crypto.randomUUID` is missing. */
export function uuid(): string {
  if (typeof crypto !== 'undefined' && typeof crypto.randomUUID === 'function') return crypto.randomUUID()
  const b = crypto.getRandomValues(new Uint8Array(16))
  b[6] = (b[6] & 0x0f) | 0x40
  b[8] = (b[8] & 0x3f) | 0x80
  const h = Array.from(b, (x) => x.toString(16).padStart(2, '0')).join('')
  return `${h.slice(0, 8)}-${h.slice(8, 12)}-${h.slice(12, 16)}-${h.slice(16, 20)}-${h.slice(20)}`
}
