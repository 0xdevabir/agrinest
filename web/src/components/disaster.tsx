'use client'

import Link from 'next/link'
import { useState } from 'react'
import { useApp, useData } from '@/lib/app'
import { taka } from '@/lib/disaster'
import type { DamageStatus, DamageType, DisasterList, DisasterType } from '@/lib/types'
import { kg } from './ui'
import './disaster.css'

/** Same markup as the national dashboard tile; kept local so national.tsx can import this file without a cycle. */
function Tile({ label, value, note }: { label: string; value: string; note?: string }) {
  return <div className="tile"><span className="sub small">{label}</span><b>{value}</b>{note && <span className="sub small">{note}</span>}</div>
}

export const EVENT_EMOJI: Record<DisasterType, string> = {
  flood: '🌊', flash_flood: '🌊', cyclone: '🌀', hailstorm: '🧊', drought: '☀️', cold_wave: '❄️',
}

export const DAMAGE_EMOJI: Record<DamageType, string> = {
  submerged: '🌊', washed_away: '🏞️', lodging: '🌾', hail: '🧊', dried: '🍂', cold_injury: '❄️', sand_cast: '⏳', other: '❓',
}

export const STATUS_LABEL: Record<DamageStatus, { bn: string; en: string; tone: 'warn' | 'ok' | 'high' }> = {
  pending: { bn: 'যাচাই বাকি', en: 'Waiting for check', tone: 'warn' },
  approved: { bn: 'অনুমোদিত', en: 'Approved', tone: 'ok' },
  adjusted: { bn: 'সংশোধিত', en: 'Adjusted', tone: 'ok' },
  rejected: { bn: 'বাতিল', en: 'Rejected', tone: 'high' },
}

export function StatusFlag({ status }: { status: DamageStatus }) {
  const { t } = useApp()
  const s = STATUS_LABEL[status]
  return <span className={`flag ${s.tone}`}>{t(s.bn, s.en)}</span>
}

const HIDE_KEY = 'agrinest.disaster.hidden'

/**
 * Home-map banner for farmers and agents with land inside an active disaster area that has no
 * damage report yet. One tap opens the 2-tap report form.
 */
export function DisasterBanner() {
  const { t, user } = useApp()
  const relevant = user?.role === 'farmer' || user?.role === 'agent'
  const { data } = useData<DisasterList>(relevant ? '/disasters?status=active' : null)
  const [hidden, setHidden] = useState<string>(() => {
    try { return sessionStorage.getItem(HIDE_KEY) ?? '' } catch { return '' }
  })

  const event = data?.events.find((e) => e.accepts_reports && e.my_fields.some((f) => !f.report_id))
  if (!relevant || !event) return null
  const open = event.my_fields.filter((f) => !f.report_id)
  const key = `${event.id}:${open.length}`
  if (hidden === key) return null

  const hide = () => {
    setHidden(key)
    try { sessionStorage.setItem(HIDE_KEY, key) } catch { /* private mode */ }
  }

  return (
    <div className="notice map-alert high" role="status">
      <Link className="map-alert-open ds-banner" href={`/disaster/${event.id}/report${open.length === 1 ? `?field=${open[0].id}` : ''}`}>
        <span className="ds-emoji" aria-hidden>{EVENT_EMOJI[event.type]}</span>
        <span>
          <b>{t(event.type_label.bn, event.type_label.en)}: {event.districts.join(', ')}</b>
          {t('ক্ষতি হলে ২ মিনিটে রিপোর্ট করুন →', 'Crop damaged? Report it in 2 minutes →')}
        </span>
      </Link>
      <button className="close" aria-label={t('বিজ্ঞপ্তি লুকান', 'Hide notification')} onClick={hide}>✕</button>
    </div>
  )
}

/** National dashboard card: active disasters with their verified losses. */
export function NationalDisasterCard() {
  const { t, num } = useApp()
  const { data } = useData<DisasterList>('/disasters?status=active')
  const events = data?.events ?? []
  if (!data) return null

  const total = events.reduce((a, e) => ({ reports: a.reports + e.stats.reports, pending: a.pending + e.stats.pending, kg: a.kg + e.stats.verified_loss_kg, bdt: a.bdt + e.stats.verified_loss_bdt }), { reports: 0, pending: 0, kg: 0, bdt: 0 })

  return (
    <section style={{ marginTop: 18 }} aria-label={t('চলমান দুর্যোগ', 'Active disasters')}>
      <div className="row" style={{ justifyContent: 'space-between', alignItems: 'baseline' }}>
        <h2 className="section-title">🛡️ {t('দুর্যোগ সুরক্ষা', 'Disaster Shield')}</h2>
        <Link href="/disaster" className="btn soft small">{t('সব দেখুন', 'See all')} →</Link>
      </div>
      {events.length === 0 ? (
        <p className="sub">{t('এখন কোনো চলমান দুর্যোগ নেই।', 'No active disasters right now.')}</p>
      ) : (
        <>
          <div className="tiles four">
            <Tile label={t('চলমান দুর্যোগ', 'Active disasters')} value={num(events.length)} />
            <Tile label={t('ক্ষতির রিপোর্ট', 'Damage reports')} value={num(total.reports)} note={t(`${num(total.pending)}টি যাচাই বাকি`, `${num(total.pending)} waiting for check`)} />
            <Tile label={t('যাচাইকৃত ক্ষতি', 'Verified loss')} value={kg(total.kg, num, t)} />
            <Tile label={t('যাচাইকৃত মূল্য', 'Verified value')} value={taka(total.bdt, num, t)} />
          </div>
          <div className="ds-events">
            {events.map((e) => (
              <Link key={e.id} href={`/disaster/${e.id}`} className="ds-event">
                <span className="ds-emoji" aria-hidden>{EVENT_EMOJI[e.type]}</span>
                <span className="grow">
                  <b>{e.name}</b>
                  <span className="ds-meta">
                    <span>{t(e.type_label.bn, e.type_label.en)}</span>
                    <span>{e.districts.join(', ')}</span>
                    <span>{t(`${num(e.stats.reports)} রিপোর্ট`, `${num(e.stats.reports)} reports`)}</span>
                    <span>{taka(e.stats.verified_loss_bdt, num, t)}</span>
                  </span>
                </span>
                <span aria-hidden>›</span>
              </Link>
            ))}
          </div>
        </>
      )}
    </section>
  )
}
