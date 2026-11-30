/* AgriNest service worker. Hand-written, no build step: it must stay plain ES2017.
 *
 *  - App shell: pages network-first (4 s), then the saved copy, then /offline.
 *  - /_next/static: cache-first (file names are content hashed).
 *  - Farmer/officer data (GET /api allowlist): network-first (6 s), saved copy as fallback,
 *    marked with X-AgriNest-Cached-At so the page can show a "cached" badge.
 *  - Map tiles: cache-first, capped by entry count.
 *  - Offline scan queue: Background Sync (tag "scan-queue"); see src/lib/scanQueue.ts.
 *
 * Nothing private is cached beyond the API allowlist: scan photos (/storage) and
 * POST/PATCH/DELETE always go to the network. The page clears the API cache on sign-in/out.
 */
const VERSION = 'v1'
const SHELL = 'agrinest-shell-' + VERSION
const STATIC = 'agrinest-static-v1'
const IMAGES = 'agrinest-img-v1'
const API = 'agrinest-api-v1' // also named in src/lib/api.ts
const TILES = 'agrinest-tiles-v1'
const KEEP = [SHELL, STATIC, IMAGES, API, TILES]

const LIMITS = { [STATIC]: 250, [IMAGES]: 120, [API]: 80, [TILES]: 700 }
const SHELL_PAGES = ['/', '/market', '/profile', '/reviews', '/farmers', '/login', '/offline']
const SHELL_FILES = ['/manifest.webmanifest', '/favicon.svg', '/icon-192.png', '/icon-512.png']
const API_CACHEABLE = [
  /^\/api\/auth\/me$/,
  /^\/api\/catalog$/,
  /^\/api\/dashboard\/(farm|agent|officer)$/,
  /^\/api\/fields(\/\d+)?$/,
  /^\/api\/guidance$/,
  /^\/api\/market$/,
  /^\/api\/scans\/queue$/,
]

/* ---------- install / activate ---------- */

self.addEventListener('install', (event) => {
  event.waitUntil((async () => {
    const shell = await caches.open(SHELL)
    await Promise.all(SHELL_FILES.map((u) => shell.add(u).catch(() => undefined)))
    // Save each page and every script/style/font it needs, so the app opens offline
    // even though the first visit loaded those files before this worker existed.
    const assets = new Set()
    await Promise.all(SHELL_PAGES.map(async (page) => {
      try {
        const res = await fetch(page, { credentials: 'same-origin' })
        if (!res.ok || res.redirected) return
        const html = await res.clone().text()
        await shell.put(page, res)
        for (const m of html.matchAll(/\/_next\/static\/[^"'\s)\\]+/g)) assets.add(m[0])
      } catch (e) { /* offline during install: the next visit fills it in */ }
    }))
    const staticCache = await caches.open(STATIC)
    const css = [...assets].filter((u) => u.endsWith('.css'))
    await Promise.all(css.map(async (u) => {
      try {
        const text = await (await fetch(u)).text()
        for (const m of text.matchAll(/\/_next\/static\/media\/[^"'\s)]+/g)) assets.add(m[0])
      } catch (e) { /* skipped */ }
    }))
    await Promise.all([...assets].map((u) => staticCache.add(u).catch(() => undefined)))
    await self.skipWaiting()
  })())
})

self.addEventListener('activate', (event) => {
  event.waitUntil((async () => {
    const names = await caches.keys()
    await Promise.all(names.filter((n) => n.startsWith('agrinest-') && !KEEP.includes(n)).map((n) => caches.delete(n)))
    if (self.registration.navigationPreload) await self.registration.navigationPreload.enable().catch(() => undefined)
    await self.clients.claim()
  })())
})

/* ---------- helpers ---------- */

const puts = {}
/** Drops the oldest entries once a cache grows past its limit (checked every 20 writes). */
async function put(name, request, response) {
  const cache = await caches.open(name)
  await cache.put(request, response)
  puts[name] = (puts[name] || 0) + 1
  if (puts[name] % 20 !== 0 || !LIMITS[name]) return
  const keys = await cache.keys()
  const extra = keys.length - LIMITS[name]
  for (let i = 0; i < extra; i++) await cache.delete(keys[i])
}

function timeout(ms) {
  return new Promise((resolve) => setTimeout(() => resolve('timeout'), ms))
}

async function stamped(response) {
  const headers = new Headers(response.headers)
  headers.set('X-AgriNest-Stored-At', new Date().toISOString())
  return new Response(await response.blob(), { status: response.status, statusText: response.statusText, headers })
}

async function asCached(response) {
  const headers = new Headers(response.headers)
  headers.set('X-AgriNest-Cached-At', response.headers.get('X-AgriNest-Stored-At') || response.headers.get('Date') || new Date().toISOString())
  return new Response(await response.blob(), { status: response.status, statusText: response.statusText, headers })
}

/* ---------- strategies ---------- */

async function cacheFirst(event, name) {
  const hit = await caches.match(event.request, { cacheName: name })
  if (hit) return hit
  const res = await fetch(event.request)
  if (res.ok && res.status === 200) event.waitUntil(put(name, event.request, res.clone()))
  return res
}

async function staleWhileRevalidate(event, name) {
  const hit = await caches.match(event.request, { cacheName: name })
  const network = fetch(event.request).then((res) => {
    if (res.ok && res.status === 200) event.waitUntil(put(name, event.request, res.clone()))
    return res
  })
  if (hit) {
    event.waitUntil(network.catch(() => undefined))
    return hit
  }
  return network
}

async function apiNetworkFirst(event) {
  const request = event.request
  const network = fetch(request).then(async (res) => {
    if (res.status === 200) await put(API, request, await stamped(res.clone()))
    if (res.status === 401) await caches.delete(API)
    return res
  })
  const saved = caches.match(request, { cacheName: API, ignoreVary: true })
  // Slow 3G: after 6 s show the saved copy, and let the network finish into the cache.
  const first = await Promise.race([network.catch(() => 'failed'), timeout(6000)])
  if (first !== 'failed' && first !== 'timeout') return first
  const hit = await saved
  if (hit) {
    event.waitUntil(network.catch(() => undefined))
    return asCached(hit)
  }
  return network // rejects offline; the page shows its own Bangla error
}

async function navigate(event) {
  const request = event.request
  const network = (async () => {
    const preload = event.preloadResponse ? await event.preloadResponse : null
    const res = preload || await fetch(request)
    if (res.ok && !res.redirected && res.type === 'basic') {
      const url = new URL(request.url)
      event.waitUntil(put(SHELL, url.pathname, res.clone()))
    }
    return res
  })()
  const first = await Promise.race([network.catch(() => 'failed'), timeout(4000)])
  if (first !== 'failed' && first !== 'timeout') return first
  const path = new URL(request.url).pathname
  const hit = await caches.match(path, { cacheName: SHELL })
  if (hit) {
    event.waitUntil(network.catch(() => undefined))
    return hit
  }
  try {
    return await network
  } catch (e) {
    return (await caches.match('/offline', { cacheName: SHELL })) ||
      new Response('<h1>অফলাইন / Offline</h1>', { status: 503, headers: { 'Content-Type': 'text/html; charset=utf-8' } })
  }
}

self.addEventListener('fetch', (event) => {
  const request = event.request
  if (request.method !== 'GET') return
  const url = new URL(request.url)
  if (url.origin !== self.location.origin) return
  const path = url.pathname

  if (path.startsWith('/api/map/tiles/')) return event.respondWith(cacheFirst(event, TILES))
  if (path.startsWith('/api/')) {
    if (API_CACHEABLE.some((re) => re.test(path)) && !url.search) event.respondWith(apiNetworkFirst(event))
    return
  }
  if (path.startsWith('/storage/')) return // private scan photos are never cached
  if (request.mode === 'navigate') return event.respondWith(navigate(event))
  if (request.headers.get('RSC')) return // client-side route payloads; a failure falls back to a full page load
  if (path.startsWith('/_next/static/')) return event.respondWith(cacheFirst(event, STATIC))
  if (/^\/(crops|marks|landing)\/|^\/(icon-|apple-touch-icon|favicon)/.test(path)) return event.respondWith(staleWhileRevalidate(event, IMAGES))
})

self.addEventListener('message', (event) => {
  if (event.data && event.data.type === 'clear-api-cache') event.waitUntil(caches.delete(API))
})

/* ---------- offline scan queue (Background Sync) ---------- */

function idb() {
  return new Promise((resolve, reject) => {
    const req = indexedDB.open('agrinest', 1)
    req.onupgradeneeded = () => {
      const db = req.result
      if (!db.objectStoreNames.contains('scan-queue')) db.createObjectStore('scan-queue', { keyPath: 'key' })
      if (!db.objectStoreNames.contains('meta')) db.createObjectStore('meta')
    }
    req.onsuccess = () => resolve(req.result)
    req.onerror = () => reject(req.error)
  })
}

function idbRun(db, store, mode, fn) {
  return new Promise((resolve, reject) => {
    const t = db.transaction(store, mode)
    const req = fn(t.objectStore(store))
    t.oncomplete = () => resolve(req && req.result)
    t.onerror = () => reject(t.error)
  })
}

async function sendQueuedScans() {
  // An open page has the freshest token and can show progress: let it do the work.
  const pages = await self.clients.matchAll({ type: 'window' })
  if (pages.length) {
    pages.forEach((c) => c.postMessage({ type: 'flush-scan-queue' }))
    return
  }
  const db = await idb()
  try {
    const auth = await idbRun(db, 'meta', 'readonly', (s) => s.get('auth'))
    if (!auth || !auth.token) return
    const items = (await idbRun(db, 'scan-queue', 'readonly', (s) => s.getAll())) || []
    for (const item of items.filter((q) => q.userId === auth.userId).sort((a, b) => a.createdAt - b.createdAt)) {
      const form = new FormData()
      item.photos.forEach((p, i) => form.append('photos[]', p, 'photo-' + (i + 1) + '.jpg'))
      if (item.note && item.note.trim()) form.append('note', item.note.trim())
      // A network failure throws here, which makes the browser retry the sync later.
      const res = await fetch('/api/fields/' + item.fieldId + '/scans', {
        method: 'POST',
        headers: { Accept: 'application/json', Authorization: 'Bearer ' + auth.token, 'Idempotency-Key': item.key },
        body: form,
      })
      if (res.status === 401) return // signed out: keep the photos until the user is back
      if (res.status === 408 || res.status === 429 || res.status >= 500) throw new Error('retry later')
      // Sent, already sent (409), or permanently rejected: either way it leaves the queue.
      await idbRun(db, 'scan-queue', 'readwrite', (s) => s.delete(item.key))
    }
  } finally {
    db.close()
  }
}

self.addEventListener('sync', (event) => {
  if (event.tag === 'scan-queue') event.waitUntil(sendQueuedScans())
})
