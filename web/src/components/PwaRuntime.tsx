'use client'

import { useEffect } from 'react'
import { useApp } from '@/lib/app'
import { QUEUE_EVENT, flushQueue, type QueueEvent } from '@/lib/scanQueue'

/**
 * Registers the service worker (production only: in dev it would cache stale bundles)
 * and sends queued offline scans when the connection returns.
 */
export function PwaRuntime() {
  const { user, t, toast } = useApp()
  const userId = user?.id

  useEffect(() => {
    if (process.env.NODE_ENV !== 'production' || !('serviceWorker' in navigator)) return
    const register = () => navigator.serviceWorker.register('/sw.js', { scope: '/' }).catch(() => undefined)
    if (document.readyState === 'complete') register()
    else {
      window.addEventListener('load', register, { once: true })
      return () => window.removeEventListener('load', register)
    }
  }, [])

  useEffect(() => {
    if (!userId) return
    const flush = () => { if (navigator.onLine) flushQueue(userId).catch(() => undefined) }
    // The service worker's Background Sync asks an open page to do the sending.
    const onMessage = (e: MessageEvent) => { if (e.data?.type === 'flush-scan-queue') flush() }
    flush()
    window.addEventListener('online', flush)
    navigator.serviceWorker?.addEventListener('message', onMessage)
    return () => {
      window.removeEventListener('online', flush)
      navigator.serviceWorker?.removeEventListener('message', onMessage)
    }
  }, [userId])

  useEffect(() => {
    const on = (e: Event) => {
      const d = (e as CustomEvent<QueueEvent>).detail
      if (d.type === 'sent') toast(`📤 ${t(`অফলাইনে তোলা ছবি পাঠানো হয়েছে: ${d.item.fieldName}`, `Offline photos sent: ${d.item.fieldName}`)}`)
      if (d.type === 'rejected') toast(`${t('অফলাইনে তোলা ছবি পাঠানো যায়নি', 'Offline photos could not be sent')}: ${d.message}`)
    }
    window.addEventListener(QUEUE_EVENT, on)
    return () => window.removeEventListener(QUEUE_EVENT, on)
  }, [t, toast])

  return null
}
