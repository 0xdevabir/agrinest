'use client'

import { useApp } from '@/lib/app'
import { useOnline, useQueuedScans } from '@/lib/network'
import { dateLabel } from './ui'

/**
 * Marks data that came from the offline cache rather than the network (hard rule 5).
 * Pass `cachedAt` from useData; renders nothing for fresh data.
 */
export function CachedBadge({ cachedAt, className = '' }: { cachedAt: string | null | undefined; className?: string }) {
  const { t, lang } = useApp()
  const online = useOnline()
  if (!cachedAt) return null
  const at = new Date(cachedAt)
  const when = Number.isNaN(at.getTime())
    ? ''
    : ` · ${dateLabel(cachedAt, lang)} ${at.toLocaleTimeString(lang === 'bn' ? 'bn-BD' : 'en-GB', { hour: '2-digit', minute: '2-digit' })}`
  return (
    <span className={`pill cached-badge${online ? '' : ' offline'} ${className}`} role="status">
      <span aria-hidden>{online ? '🕘' : '📴'}</span>
      {online ? t('সংরক্ষিত তথ্য', 'Cached') : t('অফলাইন · সংরক্ষিত তথ্য', 'Offline · cached')}{when}
    </span>
  )
}

/** A strip above the tab bar while offline or while scans wait to be sent. */
export function NetworkStatus() {
  const { t, num, user } = useApp()
  const online = useOnline()
  const queued = useQueuedScans(user?.id)
  if (online && !queued) return null
  return (
    <div className="net-status glass" role="status" aria-live="polite">
      {!online && <span>📴 {t('অফলাইন। সংরক্ষিত তথ্য দেখাচ্ছে', 'Offline. Showing saved data')}</span>}
      {queued > 0 && (
        <span>
          📤 {t(`${num(queued)}টি স্ক্যান পাঠানোর অপেক্ষায়`, `${queued} scan${queued > 1 ? 's' : ''} waiting to send`)}
          {online && ` · ${t('পাঠানো হচ্ছে…', 'sending…')}`}
        </span>
      )}
    </div>
  )
}
