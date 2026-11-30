'use client'

import Link from 'next/link'
import { useEffect, useState } from 'react'
import { useApp, useData } from '@/lib/app'
import type { AlertItem } from '@/lib/types'
import { TabGlyph } from './tab-icons'

export type AlertsResponse = { alerts: AlertItem[]; sms_enabled: boolean }

const SEEN_EVENT = 'agrinest:alerts-seen'
const seenKey = (userId: number) => `agrinest.alerts.seen.${userId}`

function readSeen(userId: number): number {
  try { return Number(localStorage.getItem(seenKey(userId))) || 0 } catch { return 0 }
}

/** Remembers the newest alert the user has looked at, so the bell stops counting it. */
export function markAlertsSeen(userId: number, alerts: AlertItem[]) {
  const newest = alerts.reduce((max, a) => Math.max(max, a.id), 0)
  if (newest <= readSeen(userId)) return
  try { localStorage.setItem(seenKey(userId), String(newest)) } catch { /* not persisted */ }
  window.dispatchEvent(new Event(SEEN_EVENT))
}

/** The id of the newest alert already seen (0 before the first visit). */
export function useSeenAlertId() {
  const { user } = useApp()
  const [seen, setSeen] = useState<number | null>(null)
  useEffect(() => {
    if (!user) return
    const update = () => setSeen(readSeen(user.id))
    update()
    window.addEventListener(SEEN_EVENT, update)
    window.addEventListener('storage', update)
    return () => { window.removeEventListener(SEEN_EVENT, update); window.removeEventListener('storage', update) }
  }, [user])
  return seen
}

/** How many alerts arrived since the user last opened the alerts page. */
export function useUnreadAlerts(): number {
  const { user } = useApp()
  const { data, reload } = useData<AlertsResponse>(user ? '/alerts' : null)
  const seen = useSeenAlertId()
  // Check again when the app comes back to the front: an SMS may have arrived meanwhile.
  useEffect(() => {
    const onShow = () => { if (document.visibilityState === 'visible') reload() }
    document.addEventListener('visibilitychange', onShow)
    return () => document.removeEventListener('visibilitychange', onShow)
  }, [reload])
  if (!data || seen === null) return 0
  return data.alerts.filter((a) => a.id > seen).length
}

export function UnreadCount({ n, className = '' }: { n: number; className?: string }) {
  const { num } = useApp()
  if (!n) return null
  return <span className={`unread ${className}`} aria-hidden>{n > 9 ? `${num(9)}+` : num(n)}</span>
}

/** A bell for map headers: opens the alerts page and shows how many are new. */
export function AlertBell() {
  const { t, num } = useApp()
  const unread = useUnreadAlerts()
  const label = unread ? t(`বিজ্ঞপ্তি, ${num(unread)}টি নতুন`, `Notifications, ${unread} new`) : t('বিজ্ঞপ্তি', 'Notifications')
  return (
    <Link href="/alerts" className="round glass bell" aria-label={label} title={label}>
      <span className="tab-ico"><TabGlyph name="bell" /></span>
      <UnreadCount n={unread} />
    </Link>
  )
}
