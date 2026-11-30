'use client'

import { useState } from 'react'
import { CachedBadge } from '@/components/network'
import { OutbreakMap } from '@/components/OutbreakLayer'
import { OutbreakCard, RiskDays, RiskPill, RiskTable } from '@/components/OutbreakPanel'
import { Mark } from '@/components/picture'
import { Empty, Sheet, Skeletons, dateLabel } from '@/components/ui'
import { useApp, useData } from '@/lib/app'
import { TREND, type Outbreak, type OutbreakList, type RiskForecast } from '@/lib/types'

/**
 * Outbreak Radar / রোগ সতর্কতা রাডার. Farmers see the outbreaks they were warned about; officers see
 * their district (or the whole country) and, for their own district only, the affected fields they
 * already have access to; admins see everything. Areas are always blurred upazila-level circles.
 */
export default function OutbreaksPage() {
  const { t, user } = useApp()
  const farmer = user?.role === 'farmer'
  const [scope, setScope] = useState<'mine' | 'all'>('mine')
  const district = user?.role === 'officer' && scope === 'mine' ? user.district : null
  const listPath = farmer ? '/outbreaks/nearby' : `/outbreaks${district ? `?district=${encodeURIComponent(district)}` : ''}`
  const list = useData<OutbreakList | { outbreaks: Outbreak[] }>(user ? listPath : null)
  const risk = useData<RiskForecast>(user ? `/outbreaks/risk${district ? `?district=${encodeURIComponent(district)}` : ''}` : null)
  const [open, setOpen] = useState<Outbreak | null>(null)
  const outbreaks = list.data?.outbreaks ?? []

  return (
    <div className="page wide">
      <h1 className="large-title">{t('রোগ সতর্কতা রাডার', 'Outbreak radar')}</h1>
      <p className="sub">
        {farmer
          ? t('আপনার জমির কাছে কৃষি কর্মকর্তা-নিশ্চিত রোগের প্রাদুর্ভাব', 'Officer-confirmed disease outbreaks near your land')
          : t('নিশ্চিত স্ক্যান থেকে শনাক্ত রোগের গুচ্ছ এবং আগামী ৫ দিনের আবহাওয়া-ভিত্তিক ঝুঁকি', 'Disease clusters from confirmed scans and weather-based risk for the next 5 days')}
      </p>
      <div className="row" style={{ gap: 8, flexWrap: 'wrap', margin: '10px 0' }}>
        <CachedBadge cachedAt={list.cachedAt ?? risk.cachedAt} />
        {user?.role === 'officer' && (
          <div className="chips">
            <button className={`chip${scope === 'mine' ? ' on' : ''}`} onClick={() => setScope('mine')}>{t('আমার জেলা', 'My district')}</button>
            <button className={`chip${scope === 'all' ? ' on' : ''}`} onClick={() => setScope('all')}>{t('সারা দেশ', 'Whole country')}</button>
          </div>
        )}
      </div>

      {list.error && !list.data && <div className="notice warn" role="status">{list.error}</div>}

      <section className="card" style={{ marginTop: 8 }}>
        <OutbreakMap outbreaks={outbreaks} focus={open} height={320} />
        <p className="sub small" style={{ marginTop: 6 }}>{t('এলাকাগুলো উপজেলা পর্যায়ে ঝাপসা বৃত্ত; কোনো কৃষকের জমি বা নাম দেখানো হয় না।', 'Areas are blurred upazila-level circles; no farmer\'s field or name is shown.')}</p>
      </section>

      <h2 className="section-title">{t('সক্রিয় প্রাদুর্ভাব', 'Active outbreaks')}</h2>
      {!list.data ? <Skeletons n={2} /> : outbreaks.length
        ? <div className="stack">{outbreaks.map((o) => <OutbreakCard key={o.id} o={o} onOpen={() => setOpen(o)} />)}</div>
        : <Empty icon={<Mark name="done" frame="empty" />}>{farmer ? t('আপনার জমির কাছে কোনো প্রাদুর্ভাব নেই', 'No outbreak near your land') : t('এখন কোনো সক্রিয় প্রাদুর্ভাব নেই', 'No active outbreaks right now')}</Empty>}

      {!farmer && (
        <>
          <h2 className="section-title">{t('জেলাভিত্তিক ঝুঁকি, আগামী ৫ দিন', 'District risk, next 5 days')}</h2>
          {risk.data ? <RiskTable rows={risk.data.districts} /> : risk.error ? <div className="notice warn" role="status">{risk.error}</div> : <Skeletons n={1} />}
          {risk.data?.weather_cached && <p className="sub small" style={{ marginTop: 6 }}>{t('কিছু জেলার আবহাওয়ার তথ্য ক্যাশ থেকে নেওয়া।', 'Some districts use cached weather data.')}</p>}
        </>
      )}

      {open && <OutbreakDetail id={open.id} fallback={open} onClose={() => setOpen(null)} />}
    </div>
  )
}

function OutbreakDetail({ id, fallback, onClose }: { id: number; fallback: Outbreak; onClose: () => void }) {
  const { t, num, lang } = useApp()
  const { data } = useData<{ outbreak: Outbreak }>(`/outbreaks/${id}`)
  const risk = useData<RiskForecast>(`/outbreaks/risk?district=${encodeURIComponent(fallback.district)}`)
  const o = { ...fallback, ...(data?.outbreak ?? {}) }
  const trend = o.trend ? TREND[o.trend] : null
  const row = risk.data?.districts[0]

  return (
    <Sheet title={t(o.disease_bn, o.disease_en)} subtitle={`${o.upazila ? `${o.upazila}, ` : ''}${t(o.district_bn, o.district)}`} onClose={onClose}>
      <div className="stack">
        <div className="row" style={{ gap: 8, flexWrap: 'wrap' }}>
          <RiskPill level={o.risk.level} />
          {trend && <span className="pill">{t(trend.bn, trend.en)}</span>}
          {o.risk.weather_cached && <span className="pill cached-badge">{t('আবহাওয়া: ক্যাশ', 'Weather: cached')}</span>}
        </div>
        <p>
          {num(o.case_count)} {t('টি ঘটনা', 'cases')} · {num(o.verified_count)} {t('টি কর্মকর্তা-নিশ্চিত', 'confirmed by an officer')} · {t('এলাকা প্রায়', 'area about')} {num(o.radius_km)} {t('কিমি ব্যাসার্ধ', 'km radius')}
          {o.first_seen_at && <><br />{t('প্রথম দেখা', 'First seen')} {dateLabel(o.first_seen_at, lang)}{o.last_seen_at && ` · ${t('সর্বশেষ', 'last')} ${dateLabel(o.last_seen_at, lang)}`}</>}
        </p>
        {(o.risk.why_bn || o.risk.why_en) && (
          <div className="notice info"><span aria-hidden>🌦️</span><span><b>{t('কেন এই ঝুঁকি:', 'Why this risk:')}</b> {t(o.risk.why_bn ?? '', o.risk.why_en ?? '')}</span></div>
        )}
        {row && <div><b className="small">{t('আগামী ৫ দিন', 'Next 5 days')}</b><div style={{ marginTop: 6 }}><RiskDays days={row.days} /></div></div>}
        <div className="notice warn"><span aria-hidden>⚠️</span><span>{t(o.advice_bn, o.advice_en)}</span></div>
        {o.distance_km !== undefined && o.my_field && (
          <p className="sub">{t(`আপনার জমি "${o.my_field.name}" থেকে প্রায় ${num(o.distance_km)} কিমি দূরে।`, `About ${o.distance_km} km from your field "${o.my_field.name}".`)}</p>
        )}
        {o.cases && o.cases.length > 0 && (
          <div>
            <h3 style={{ fontSize: 15, fontWeight: 700, margin: '6px 0' }}>{t('আক্রান্ত জমি (শুধু আপনার জেলার কর্মকর্তা দেখতে পান)', 'Affected fields (visible to your district\'s officers only)')}</h3>
            <ul className="stack" style={{ listStyle: 'none', padding: 0 }}>
              {o.cases.map((c) => (
                <li key={c.field_id} className="row between">
                  <span>{c.field_name}{c.upazila && <span className="sub small"> · {c.upazila}</span>}</span>
                  <span className="pill">{c.verified ? t('নিশ্চিত', 'Confirmed') : t('এআই সন্দেহ', 'AI suspected')}</span>
                </li>
              ))}
            </ul>
          </div>
        )}
      </div>
    </Sheet>
  )
}
