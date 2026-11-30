'use client'

import Link from 'next/link'
import { useEffect, useState } from 'react'
import { markAlertsSeen, type AlertsResponse } from '@/components/alerts'
import { CachedBadge } from '@/components/network'
import { Mark, type MarkName } from '@/components/picture'
import { Empty, Skeletons, dateLabel } from '@/components/ui'
import { useApp, useData } from '@/lib/app'

const TYPE: Record<string, { icon: MarkName; bn: string; en: string }> = {
  scan_verdict: { icon: 'officer', bn: 'স্ক্যানের ফল', en: 'Scan result' },
  weather_high: { icon: 'storm', bn: 'আবহাওয়া সতর্কতা', en: 'Weather warning' },
  offer_accepted: { icon: 'handshake', bn: 'চুক্তি হয়েছে', en: 'Deal done' },
  offer_countered: { icon: 'coins', bn: 'পাল্টা দর', en: 'Counter offer' },
}

const SMS: Record<string, { bn: string; en: string; cls: string }> = {
  sent: { bn: 'SMS পাঠানো হয়েছে', en: 'SMS sent', cls: 'ok' },
  queued: { bn: 'SMS পাঠানোর অপেক্ষায়', en: 'SMS queued', cls: '' },
  failed: { bn: 'SMS যায়নি', en: 'SMS failed', cls: 'high' },
  skipped_no_consent: { bn: 'শুধু অ্যাপে (SMS বন্ধ)', en: 'In app only (SMS off)', cls: '' },
}

export default function AlertsPage() {
  const { t, lang, user } = useApp()
  const { data, error, cachedAt } = useData<AlertsResponse>('/alerts')
  // Remember what was new on arrival, so it stays highlighted while the bell resets.
  const [newSince, setNewSince] = useState<number | null>(null)

  useEffect(() => {
    if (!user || !data) return
    if (newSince === null) {
      try { setNewSince(Number(localStorage.getItem(`agrinest.alerts.seen.${user.id}`)) || 0) } catch { setNewSince(0) }
    }
    markAlertsSeen(user.id, data.alerts)
  }, [user, data, newSince])

  const time = (iso: string) => `${dateLabel(iso, lang)} ${new Date(iso).toLocaleTimeString(lang === 'bn' ? 'bn-BD' : 'en-GB', { hour: '2-digit', minute: '2-digit' })}`

  return (
    <div className="page">
      <h1 className="large-title">{t('বিজ্ঞপ্তি', 'Notifications')}</h1>
      <p className="sub">{t('স্ক্যানের ফল, আবহাওয়া সতর্কতা ও বাজারের খবর।', 'Scan results, weather warnings and market news.')}</p>
      <div style={{ margin: '12px 0' }}><CachedBadge cachedAt={cachedAt} /></div>

      {data && !data.sms_enabled && (
        <div className="notice info" style={{ marginBottom: 12 }}>
          <span aria-hidden>📱</span>
          <span>{t('এই খবরগুলো SMS-এ পেতে চাইলে ', 'To get these by SMS too, ')}<Link href="/privacy" style={{ textDecoration: 'underline', fontWeight: 600 }}>{t('SMS-এ সম্মতি দিন', 'turn on SMS consent')}</Link>.</span>
        </div>
      )}

      {error && !data && <div className="notice high" role="alert">{error}</div>}
      {!data && !error && <Skeletons n={4} />}
      {data && data.alerts.length === 0 && <Empty icon={<Mark name="inbox" frame="empty" />}>{t('এখনো কোনো বিজ্ঞপ্তি নেই', 'No notifications yet')}</Empty>}
      {data && data.alerts.length > 0 && (
        <ul className="group" style={{ listStyle: 'none', margin: 0, padding: 0 }}>
          {data.alerts.map((a) => {
            const type = TYPE[a.type] ?? { icon: 'alert' as MarkName, bn: 'বিজ্ঞপ্তি', en: 'Notification' }
            const sms = SMS[a.sms_status]
            const fresh = newSince !== null && a.id > newSince
            return (
              <li key={a.id} className="cell" style={{ alignItems: 'flex-start' }}>
                <span className="icon-tile" aria-hidden><Mark name={type.icon} /></span>
                <div className="grow">
                  <div className="row between">
                    <b>{t(type.bn, type.en)}{fresh && <span className="unread" style={{ marginLeft: 8 }}>{t('নতুন', 'New')}</span>}</b>
                    <span className="sub small">{time(a.created_at)}</span>
                  </div>
                  <p style={{ margin: '4px 0' }}>{a.text}</p>
                  {sms && <span className={`flag ${sms.cls}`} style={{ fontWeight: 500 }}>{t(sms.bn, sms.en)}</span>}
                </div>
              </li>
            )
          })}
        </ul>
      )}
    </div>
  )
}
