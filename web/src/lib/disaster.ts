import { ApiError, NET_MESSAGES, getToken } from './api'

/**
 * Fetches a private file (damage photo, voice note, CSV, printable report) with the login token.
 * These routes never have public URLs, so a plain <img src> or <a href> cannot load them.
 */
export async function fetchBlob(path: string, timeoutMs = 30_000): Promise<Blob> {
  const token = getToken()
  const abort = new AbortController()
  const timer = setTimeout(() => abort.abort(), timeoutMs)
  let res: Response
  try {
    res = await fetch(`/api${path}`, { headers: token ? { Authorization: `Bearer ${token}` } : {}, signal: abort.signal, cache: 'no-store' })
  } catch {
    throw abort.signal.aborted ? new ApiError(NET_MESSAGES.timeout, 408) : new ApiError(NET_MESSAGES.offline, 0)
  } finally {
    clearTimeout(timer)
  }
  if (!res.ok) {
    const msg = res.status === 403 ? NET_MESSAGES.forbidden : res.status === 404 ? NET_MESSAGES.notFound : res.status >= 500 ? NET_MESSAGES.server : NET_MESSAGES.generic
    throw new ApiError(msg, res.status)
  }
  return res.blob()
}

/** Saves the audited CSV export (summary, or per-farmer detail for officers). */
export async function downloadCsv(eventId: number, detail: boolean) {
  const blob = await fetchBlob(`/disasters/${eventId}/export.csv${detail ? '?detail=1' : ''}`)
  const url = URL.createObjectURL(blob)
  const a = document.createElement('a')
  a.href = url
  a.download = `disaster-${eventId}${detail ? '-detail' : ''}-${new Date().toISOString().slice(0, 10)}.csv`
  document.body.appendChild(a)
  a.click()
  a.remove()
  setTimeout(() => URL.revokeObjectURL(url), 10_000)
}

/**
 * Opens the printable Bangla DAE-style report in a new tab. The tab is opened before the fetch
 * so pop-up blockers allow it, then pointed at the blob once it arrives.
 */
export async function openReport(eventId: number) {
  const tab = window.open('', '_blank')
  try {
    const blob = await fetchBlob(`/disasters/${eventId}/report`)
    const url = URL.createObjectURL(new Blob([blob], { type: 'text/html' }))
    if (tab) tab.location.href = url
    else window.location.href = url
    setTimeout(() => URL.revokeObjectURL(url), 60_000)
  } catch (e) {
    tab?.close()
    throw e
  }
}

/** Taka with lakh/crore, like the national dashboard. */
export function taka(v: number, num: (v: number | string) => string, t: (bn: string, en: string) => string) {
  if (v >= 1e7) return `৳${num(Math.round(v / 1e5) / 100)} ${t('কোটি', 'crore')}`
  if (v >= 1e5) return `৳${num(Math.round(v / 1e3) / 100)} ${t('লাখ', 'lakh')}`
  return `৳${num(Math.round(v))}`
}
