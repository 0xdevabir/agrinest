'use client'

import { useEffect, useState, useSyncExternalStore } from 'react'
import { QUEUE_EVENT, listQueued, type QueueEvent } from './scanQueue'

function subscribe(cb: () => void) {
  window.addEventListener('online', cb)
  window.addEventListener('offline', cb)
  return () => {
    window.removeEventListener('online', cb)
    window.removeEventListener('offline', cb)
  }
}

/**
 * True while the browser thinks it has a connection. `navigator.onLine` can say
 * "online" on a dead network, so callers must still handle failed requests.
 */
export function useOnline() {
  return useSyncExternalStore(subscribe, () => navigator.onLine, () => true)
}

/** How many scans this user has waiting in the offline queue. */
export function useQueuedScans(userId: number | null | undefined) {
  const [count, setCount] = useState(0)
  useEffect(() => {
    if (!userId) { setCount(0); return }
    listQueued(userId).then((q) => setCount(q.length)).catch(() => undefined)
    const on = (e: Event) => { const d = (e as CustomEvent<QueueEvent>).detail; if (d.type === 'changed') setCount(d.count) }
    window.addEventListener(QUEUE_EVENT, on)
    return () => window.removeEventListener(QUEUE_EVENT, on)
  }, [userId])
  return count
}
