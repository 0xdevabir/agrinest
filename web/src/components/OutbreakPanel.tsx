'use client'

import Link from 'next/link'
import { useState } from 'react'
import { useApp, useData } from '@/lib/app'
import { RISK, TREND, type DistrictRisk, type Outbreak, type OutbreakList, type RiskForecast, type RiskLevel } from '@/lib/types'
import { CachedBadge } from './network'
import { OutbreakMap, OutbreakToggle } from './OutbreakLayer'
import { Mark } from './picture'
import { Skeletons, dateLabel } from './ui'

/** A coloured risk label; the text colour keeps 4.5:1 contrast. */
export function RiskPill({ level }: { level: RiskLevel }) {
  const { t } = useApp()
  const r = RISK[level] ?? RISK.none
  return <span className="pill" style={{ background: `${r.color}22`, color: r.text }}>{t(r.bn, r.en)}</span>
}

function weekday(day: string, lang: string) {
  return new Date(`${day}T00:00:00`).toLocaleDateString(lang === 'bn' ? 'bn-BD' : 'en-GB', { weekday: 'short' })
}

/** Five small squares, one per forecast day, coloured by that day's risk. */
export function RiskDays({ days }: { days: DistrictRisk['days'] }) {
  const { t, lang } = useApp()
  if (!days.length) return <span className="sub small">{t('পূর্বাভাস নেই', 'No forecast')}</span>
  return (
    <span style={{ display: 'inline-flex', gap: 4 }}>
      {days.map((d) => {
        const r = RISK[d.level] ?? RISK.none
        return (
          <span key={d.day} title={`${weekday(d.day, lang)}: ${t(r.bn, r.en)}`} style={{ display: 'inline-flex', flexDirection: 'column', alignItems: 'center', fontSize: 11 }}>
            <span aria-hidden style={{ width: 18, height: 18, borderRadius: 4, background: r.color, opacity: d.level === 'none' ? 0.35 : 0.9 }} />
            <span>{weekday(d.day, lang)}</span>
          </span>
        )
      })}
    </span>
  )
}

/** The district risk table: next 5 days, highest risk first. */
export function RiskTable({ rows, limit }: { rows: DistrictRisk[]; limit?: number }) {
  const { t, num } = useApp()
  const shown = limit ? rows.slice(0, limit) : rows
  if (!shown.length) return <p className="sub">{t('কোনো জেলার ঝুঁকির তথ্য নেই', 'No district risk data yet')}</p>
  return (
    <div className="table-wrap card">
      <table>
        <thead><tr><th>{t('জেলা', 'District')}</th><th>{t('ঝুঁকি', 'Risk')}</th><th>{t('রোগ', 'Disease')}</th><th>{t('আগামী ৫ দিন', 'Next 5 days')}</th><th>{t('ঘটনা', 'Cases')}</th><th>{t('কেন', 'Why')}</th></tr></thead>
        <tbody>
          {shown.map((d) => (
            <tr key={d.district}>
              <th scope="row">{t(d.district_bn, d.district)}</th>
              <td><RiskPill level={d.level} /></td>
              <td>{t(d.disease_bn, d.disease_en)}</td>
              <td><RiskDays days={d.days} /></td>
              <td>{d.cases ? `${num(d.cases)} (${num(d.verified)} ${t('নিশ্চিত', 'confirmed')})` : '–'}</td>
              <td style={{ whiteSpace: 'normal', minWidth: 260, fontSize: 13 }}>{t(d.why_bn, d.why_en)}{d.weather_cached && <span className="pill" style={{ marginLeft: 6 }}>{t('ক্যাশ', 'cached')}</span>}</td>
            </tr>
          ))}
        </tbody>
      </table>
    </div>
  )
}

/** One outbreak as a card: disease, place (upazila/district only), size, trend and risk. */
export function OutbreakCard({ o, onOpen }: { o: Outbreak; onOpen?: () => void }) {
  const { t, num, lang } = useApp()
  const trend = o.trend ? TREND[o.trend] : null
  const body = (
    <>
      <span className="icon-tile" aria-hidden><Mark name="alert" /></span>
      <span className="grow" style={{ minWidth: 0, textAlign: 'left' }}>
        <b style={{ display: 'block' }}>{t(o.disease_bn, o.disease_en)} · {o.upazila ? `${o.upazila}, ` : ''}{t(o.district_bn, o.district)}</b>
        <span className="sub small" style={{ display: 'block' }}>
          {num(o.case_count)} {t('টি ঘটনা', 'cases')} · {num(o.verified_count)} {t('টি নিশ্চিত', 'confirmed')}
          {trend && ` · ${t(trend.bn, trend.en)}`}
          {o.last_seen_at && ` · ${t('সর্বশেষ', 'last')} ${dateLabel(o.last_seen_at, lang)}`}
        </span>
      </span>
      <RiskPill level={o.risk.level} />
    </>
  )
  return onOpen
    ? <button className="quest" style={{ width: '100%', background: 'var(--card)' }} onClick={onOpen}>{body}</button>
    : <div className="quest" style={{ background: 'var(--card)', cursor: 'default' }}>{body}</div>
}

/** National dashboard: map with a toggle, top outbreaks and the 5-day district risk table. */
export function EarlyWarningPanel() {
  const { t, num } = useApp()
  const list = useData<OutbreakList>('/outbreaks')
  const risk = useData<RiskForecast>('/outbreaks/risk')
  const [show, setShow] = useState(true)
  const outbreaks = list.data?.outbreaks ?? []
  const weatherCached = risk.data?.weather_cached || outbreaks.some((o) => o.risk.weather_cached)

  return (
    <section aria-labelledby="early-warning">
      <div className="row between" style={{ flexWrap: 'wrap', gap: 8 }}>
        <h2 id="early-warning" className="section-title">{t('আগাম সতর্কতা: রোগ রাডার', 'Early warning: outbreak radar')}</h2>
        <div className="row" style={{ gap: 8, flexWrap: 'wrap' }}>
          <CachedBadge cachedAt={list.cachedAt ?? risk.cachedAt} />
          {weatherCached && <span className="pill cached-badge">{t('আবহাওয়া: ক্যাশ', 'Weather: cached')}</span>}
          <OutbreakToggle on={show} onChange={setShow} count={outbreaks.length} className="chip" />
          <Link className="chip" href="/outbreaks" style={{ display: 'inline-flex', alignItems: 'center' }}>{t('সব দেখুন', 'See all')}</Link>
        </div>
      </div>
      {list.error && !list.data && <div className="notice warn" role="status">{list.error}</div>}
      <div className="panels">
        <section className="card">
          <OutbreakMap outbreaks={outbreaks} visible={show} height={300} />
          <p className="sub small" style={{ marginTop: 6 }}>{t('এলাকাগুলো উপজেলা পর্যায়ে ঝাপসা বৃত্ত হিসেবে দেখানো হয়েছে; কোনো কৃষকের জমি দেখানো হয় না।', 'Areas are blurred circles at upazila level; no farmer\'s field is shown.')}</p>
        </section>
        <section className="card">
          <h2>{t('সক্রিয় প্রাদুর্ভাব', 'Active outbreaks')} {list.data && `(${num(outbreaks.length)})`}</h2>
          {!list.data ? <Skeletons n={2} /> : outbreaks.length
            ? <div className="stack">{outbreaks.slice(0, 5).map((o) => <OutbreakCard key={o.id} o={o} />)}</div>
            : <p className="sub">{t('এখন কোনো সক্রিয় প্রাদুর্ভাব নেই', 'No active outbreaks right now')}</p>}
        </section>
      </div>
      <h3 className="section-title" style={{ fontSize: 17 }}>{t('জেলাভিত্তিক ঝুঁকি, আগামী ৫ দিন', 'District risk, next 5 days')}</h3>
      {risk.data ? <RiskTable rows={risk.data.districts} limit={12} /> : risk.error ? <div className="notice warn" role="status">{risk.error}</div> : <Skeletons n={1} />}
    </section>
  )
}

/**
 * Farmer home: a warning when a confirmed outbreak is near one of their fields, with a button that
 * opens that field's scan. Shows the area and distance only, never who else is affected.
 */
export function OutbreakBanner({ onScan }: { onScan: (fieldId: number) => void }) {
  const { t, num } = useApp()
  const { data } = useData<{ outbreaks: Outbreak[] }>('/outbreaks/nearby')
  const [hidden, setHidden] = useState<number[]>([])
  const o = data?.outbreaks.find((x) => !hidden.includes(x.id))
  if (!o) return null
  const place = o.upazila ?? t(o.district_bn, o.district)
  const fieldName = o.my_field?.name ?? t('আপনার জমি', 'your land')
  return (
    <div className={`notice map-alert ${o.risk.level === 'high' ? 'high' : 'warn'}`} role="alert">
      <span aria-hidden><Mark name="alert" frame="inline" /></span>
      <span className="grow">
        <b>{t('রোগ সতর্কতা:', 'Disease warning:')}</b>{' '}
        {t(
          `${place}-এ ${o.disease_bn} দেখা দিয়েছে, ${fieldName} থেকে প্রায় ${num(o.distance_km ?? 1)} কিমি দূরে। আপনার ফসল পরীক্ষা করে স্ক্যান করুন।`,
          `${o.disease_en} found in ${place}, about ${num(o.distance_km ?? 1)} km from ${fieldName}. Check your crop and scan it.`,
        )}
        <span className="row" style={{ gap: 8, marginTop: 8, flexWrap: 'wrap' }}>
          {o.my_field && <button className="btn small" onClick={() => onScan(o.my_field!.id)}>📷 {t('জমি স্ক্যান করুন', 'Scan your field')}</button>}
          <Link className="btn soft small" href="/outbreaks">{t('বিস্তারিত', 'Details')}</Link>
        </span>
      </span>
      <button className="close" aria-label={t('বিজ্ঞপ্তি লুকান', 'Hide notification')} onClick={() => setHidden([...hidden, o.id])}>✕</button>
    </div>
  )
}
