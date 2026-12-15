/**
 * Offline scan queue. Photos taken without a connection are kept in IndexedDB and sent
 * when the phone is back online: by the page (`online` event, app start) or by the service
 * worker (Background Sync, Chrome/Android). Both paths send the same Idempotency-Key that
 * the attempt was given, so a scan sent twice is stored once.
 *
 * public/sw.js reads the same database; keep DB, stores and record shape in sync with it.
 */
import { ApiError, upload, type ApiBody } from './api'
import { normalizeScan } from './scans'
import type { Scan } from './types'

const DB = 'agrinest'
const VERSION = 1
const QUEUE = 'scan-queue'
const META = 'meta'
export const SYNC_TAG = 'scan-queue'
export const QUEUE_EVENT = 'agrinest:scan-queue'

export type QueuedScan = {
  key: string
  userId: number
  fieldId: number
  fieldName: string
  note: string
  photos: Blob[]
  createdAt: number
  attempts: number
  lastError?: string
}

export type QueueEvent =
  | { type: 'changed'; count: number }
  | { type: 'sent'; item: QueuedScan; scan: Scan }
  | { type: 'rejected'; item: QueuedScan; message: string }

function open(): Promise<IDBDatabase> {
  return new Promise((resolve, reject) => {
    if (typeof indexedDB === 'undefined') return reject(new Error('IndexedDB unavailable'))
    const req = indexedDB.open(DB, VERSION)
    req.onupgradeneeded = () => {
      const db = req.result
      if (!db.objectStoreNames.contains(QUEUE)) db.createObjectStore(QUEUE, { keyPath: 'key' })
      if (!db.objectStoreNames.contains(META)) db.createObjectStore(META)
    }
    req.onsuccess = () => resolve(req.result)
    req.onerror = () => reject(req.error)
  })
}

async function tx<T>(store: string, mode: IDBTransactionMode, fn: (s: IDBObjectStore) => IDBRequest<T> | void): Promise<T | undefined> {
  const db = await open()
  try {
    return await new Promise<T | undefined>((resolve, reject) => {
      const t = db.transaction(store, mode)
      const req = fn(t.objectStore(store))
      t.oncomplete = () => resolve(req ? req.result : undefined)
      t.onerror = () => reject(t.error)
      t.onabort = () => reject(t.error)
    })
  } finally {
    db.close()
  }
}

function emit(detail: QueueEvent) {
  window.dispatchEvent(new CustomEvent<QueueEvent>(QUEUE_EVENT, { detail }))
}

async function changed(userId: number) {
  emit({ type: 'changed', count: (await listQueued(userId).catch(() => [])).length })
}

/** The service worker sends queued scans as this user when no page is open. */
export async function saveAuth(auth: { token: string; userId: number } | null) {
  await tx(META, 'readwrite', (s) => { if (auth) s.put(auth, 'auth'); else s.delete('auth') }).catch(() => undefined)
}

export async function listQueued(userId: number): Promise<QueuedScan[]> {
  const all = (await tx<QueuedScan[]>(QUEUE, 'readonly', (s) => s.getAll() as IDBRequest<QueuedScan[]>)) ?? []
  return all.filter((q) => q.userId === userId).sort((a, b) => a.createdAt - b.createdAt)
}

export async function enqueueScan(item: Omit<QueuedScan, 'createdAt' | 'attempts'>) {
  await tx(QUEUE, 'readwrite', (s) => s.put({ ...item, createdAt: Date.now(), attempts: 0 }))
  await changed(item.userId)
  requestBackgroundSync()
}

async function remove(key: string) {
  await tx(QUEUE, 'readwrite', (s) => s.delete(key))
}

export function requestBackgroundSync() {
  if (!('serviceWorker' in navigator)) return
  navigator.serviceWorker.ready
    .then((reg) => (reg as ServiceWorkerRegistration & { sync?: { register: (tag: string) => Promise<void> } }).sync?.register(SYNC_TAG))
    .catch(() => undefined)
}

export function scanForm(photos: Blob[], note: string) {
  const form = new FormData()
  photos.forEach((p, i) => form.append('photos[]', p, `photo-${i + 1}.jpg`))
  if (note.trim()) form.append('note', note.trim())
  return form
}

let flushing: Promise<void> | null = null

/** Sends this user's queued scans, oldest first. Stops at the first network failure. */
export function flushQueue(userId: number): Promise<void> {
  if (flushing) return flushing
  flushing = (async () => {
    const items = await listQueued(userId).catch(() => [])
    for (const item of items) {
      if (!navigator.onLine) break
      try {
        const { data } = await upload<ApiBody>(`/fields/${item.fieldId}/scans`, scanForm(item.photos, item.note), { idempotencyKey: item.key })
        await remove(item.key)
        emit({ type: 'sent', item, scan: normalizeScan(data) })
      } catch (e) {
        const err = e as ApiError
        // 409: the server already has this key (sent before the answer was lost).
        if (err.status === 409) { await remove(item.key); continue }
        if (err.status === 0 || err.status === 408 || err.status === 429 || err.status >= 500) {
          await tx(QUEUE, 'readwrite', (s) => s.put({ ...item, attempts: item.attempts + 1, lastError: err.message })).catch(() => undefined)
          break
        }
        // A permanent rejection (land deleted, no permission, invalid photo) will never succeed.
        await remove(item.key)
        emit({ type: 'rejected', item, message: err.message })
      }
    }
    await changed(userId)
  })().finally(() => { flushing = null })
  return flushing
}
