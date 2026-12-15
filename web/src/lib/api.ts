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

/** The language chosen in the app; the API answers in Bangla unless told `X-Locale: en`. */
let locale: 'bn' | 'en' = 'bn'
export function setApiLocale(l: 'bn' | 'en') { locale = l }

/** A parsed JSON body whose shape the caller checks field by field. */
// eslint-disable-next-line @typescript-eslint/no-explicit-any -- untyped JSON from the server
export type ApiBody = Record<string, any>

export class ApiError extends Error {
  /** `data` is the parsed error body, for extra fields such as `max_quantity_kg`. */
  constructor(message: string, public status: number, public data: ApiBody | null = null) { super(message) }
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

/** One half of a "বাংলা / English" message, in the chosen language. */
export function inLocale(message: string) {
  const [bn, en] = message.split(' / ')
  return locale === 'en' ? en ?? bn : bn
}

/** The throttle message, with the wait from Retry-After when the server sends one. */
function throttled(retryAfter: string | null) {
  const seconds = Number(retryAfter)
  if (!retryAfter || !Number.isFinite(seconds) || seconds <= 0) return inLocale(NET_MESSAGES.tooMany)
  const minutes = Math.max(1, Math.ceil(seconds / 60))
  return locale === 'en'
    ? `Too many tries. Try again in ${minutes} minute${minutes > 1 ? 's' : ''}.`
    : `অনেকবার চেষ্টা করা হয়েছে। ${String(minutes).replace(/\d/g, (d) => '০১২৩৪৫৬৭৮৯'[Number(d)])} মিনিট পরে আবার চেষ্টা করুন।`
}

function errorFor(status: number, data: ApiBody | null, retryAfter: string | null = null): ApiError {
  // Some answers carry their own English text next to Bangla field errors (the listing cap, consent).
  if (locale === 'en' && status < 500 && typeof data?.message_en === 'string' && data.message_en) return new ApiError(data.message_en, status, data)
  // Field errors come first: the login throttle, for one, explains itself under errors.phone.
  const first = data?.errors ? (Object.values(data.errors)[0] as string[] | undefined)?.[0] : null
  if (first) return new ApiError(first, status, data)
  // Laravel's own throttle answers in English ("Too Many Attempts."), so it is replaced.
  if (status === 429) return new ApiError(throttled(retryAfter), status, data)
  const fallback = inLocale(
    status === 408 || status === 504 ? NET_MESSAGES.timeout
      : status === 413 ? NET_MESSAGES.tooLarge
        : status === 403 ? NET_MESSAGES.forbidden
          : status === 404 ? NET_MESSAGES.notFound
            : status >= 500 ? NET_MESSAGES.server
              : NET_MESSAGES.generic,
  )
  // Server text is kept for 4xx (it explains the problem); 5xx text is rarely useful to a farmer.
  const text = locale === 'en' && typeof data?.message_en === 'string' ? data.message_en : data?.message
  return new ApiError(status < 500 && typeof text === 'string' && text ? text : fallback, status, data)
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
export async function apiRequest<T = unknown>(path: string, opts: Opts = {}): Promise<{ data: T; cachedAt: string | null; status: number }> {
  const token = getToken()
  const headers: Record<string, string> = { Accept: 'application/json', ...opts.headers }
  if (token) headers.Authorization = `Bearer ${token}`
  if (locale === 'en') headers['X-Locale'] = 'en'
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
    throw abort.signal.aborted ? new ApiError(inLocale(NET_MESSAGES.timeout), 408) : new ApiError(inLocale(NET_MESSAGES.offline), 0)
  } finally {
    clearTimeout(timer)
  }

  const data = await res.json().catch(() => null)
  onUnauthorized(res.status, !!token)
  if (!res.ok) throw errorFor(res.status, data, res.headers.get('Retry-After'))
  return { data: data as T, cachedAt: res.headers.get(CACHED_AT), status: res.status }
}

export async function api<T = unknown>(path: string, opts: Opts = {}): Promise<T> {
  return (await apiRequest<T>(path, opts)).data
}

/**
 * POSTs a form with upload progress (fetch cannot report it). The same `idempotencyKey`
 * must be sent on every retry of one attempt, so the server never stores it twice.
 */
export function upload<T = unknown>(path: string, form: FormData, opts: { idempotencyKey?: string; onProgress?: (sent: number, total: number) => void; signal?: AbortSignal } = {}): Promise<{ data: T; status: number }> {
  return new Promise((resolve, reject) => {
    const token = getToken()
    const xhr = new XMLHttpRequest()
    xhr.open('POST', `/api${path}`)
    xhr.setRequestHeader('Accept', 'application/json')
    if (token) xhr.setRequestHeader('Authorization', `Bearer ${token}`)
    if (locale === 'en') xhr.setRequestHeader('X-Locale', 'en')
    if (opts.idempotencyKey) xhr.setRequestHeader('Idempotency-Key', opts.idempotencyKey)
    // Long enough for a few compressed photos on slow 3G, short enough not to hang forever.
    xhr.timeout = 180_000
    xhr.upload.onprogress = (e) => { if (e.lengthComputable) opts.onProgress?.(e.loaded, e.total) }
    xhr.onload = () => {
      let data: ApiBody | null = null
      try { data = JSON.parse(xhr.responseText) } catch { /* not JSON */ }
      onUnauthorized(xhr.status, !!token)
      if (xhr.status >= 200 && xhr.status < 300) resolve({ data: data as T, status: xhr.status })
      else reject(errorFor(xhr.status, data, xhr.getResponseHeader('Retry-After')))
    }
    xhr.onerror = () => reject(new ApiError(inLocale(NET_MESSAGES.offline), 0))
    xhr.ontimeout = () => reject(new ApiError(inLocale(NET_MESSAGES.timeout), 408))
    xhr.onabort = () => reject(new ApiError(inLocale(NET_MESSAGES.offline), 0))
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
