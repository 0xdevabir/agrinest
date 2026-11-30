'use client'

import { useEffect, useState } from 'react'
import { CachedBadge } from '@/components/network'
import { CropPicture, Mark } from '@/components/picture'
import { HintChip, Sparkline, TrendArrow, scopeLabel, usePriceSeries, usePrices } from '@/components/prices'
import { Empty, Skeletons, dateLabel } from '@/components/ui'
import { useApp, useData } from '@/lib/app'
import type { PriceSummary } from '@/lib/types'

type Districts = { divisions: { id: number; en: string; bn: string; districts: { en: string; bn: string }[] }[] }

const DISTRICT_KEY = 'agrinest.prices.district'

/** Catalog pictures use "chili"; the price feed says "chilli". */
const picture = (commodity: string) => (commodity === 'chilli' ? 'chili' : commodity)

export default function PricesPage() {
  const { t, pick, lang, user } = useApp()
  // '' means "my district" (the server uses the profile's district).
  const [district, setDistrict] = useState('')
  useEffect(() => { try { setDistrict(localStorage.getItem(DISTRICT_KEY) ?? '') } catch { /* default district */ } }, [])
  const choose = (d: string) => {
    setDistrict(d)
    try { if (d) localStorage.setItem(DISTRICT_KEY, d); else localStorage.removeItem(DISTRICT_KEY) } catch { /* not persisted */ }
  }
  const { data, error, cachedAt } = usePrices(district || null)
  const { data: districts } = useData<Districts>('/districts')

  const updated = data?.prices.map((p) => p.last_updated).filter(Boolean).sort().pop() ?? null
  const anyCached = data?.prices.some((p) => p.cached || p.stale)

  return (
    <div className="page">
      <h1 className="large-title">{t('বাজারদর', 'Market prices')}</h1>
      <p className="sub">{t('পাইকারি দর, প্রতি কেজি। বিক্রির আগে স্থানীয় বাজারে যাচাই করুন।', 'Wholesale prices per kg. Check your local market before selling.')}</p>

      <div style={{ margin: '14px 0 10px' }}>
        <label className="lbl" htmlFor="district">{t('জেলা', 'District')}</label>
        <select id="district" className="input" value={district} onChange={(e) => choose(e.target.value)}>
          <option value="">{t(`আমার জেলা${user?.district ? ` (${user.district})` : ''}`, `My district${user?.district ? ` (${user.district})` : ''}`)}</option>
          {districts?.divisions.map((div) => (
            <optgroup key={div.id} label={lang === 'bn' ? div.bn : div.en}>
              {div.districts.map((d) => <option key={d.en} value={d.en}>{lang === 'bn' ? d.bn : d.en}</option>)}
            </optgroup>
          ))}
        </select>
      </div>

      <div className="row" style={{ flexWrap: 'wrap', gap: 6, marginBottom: 12 }}>
        <CachedBadge cachedAt={cachedAt} />
        {/* The server's own fallback: the price feed was down and the last prices are shown (hard rule 5). */}
        {!cachedAt && anyCached && <span className="pill cached-badge" role="status">🕘 {t('সংরক্ষিত দর', 'Cached prices')}{updated ? ` · ${dateLabel(updated, lang)}` : ''}</span>}
        {!anyCached && updated && <span className="sub small">{t('হালনাগাদ', 'Updated')} {dateLabel(updated, lang)}</span>}
      </div>

      {error && !data && <div className="notice high" role="alert">{error}</div>}
      {!data && !error && <Skeletons n={5} />}
      {data && data.prices.length === 0 && <Empty icon={<Mark name="coins" frame="empty" />}>{t('এখনো কোনো দর নেই', 'No prices yet')}</Empty>}
      {data && data.prices.length > 0 && (
        <div className="group">
          {data.prices.map((p) => <PriceRow key={p.commodity} price={p} district={district || null} />)}
        </div>
      )}

      {data && <p className="sub small" style={{ marginTop: 14 }}>{pick(data.disclaimer)}</p>}
    </div>
  )
}

function PriceRow({ price, district }: { price: PriceSummary; district: string | null }) {
  const { t, pick, num, lang } = useApp()
  // The list leaves out the daily series; each row asks for its own (cached after the first visit).
  const { data } = usePriceSeries(price.commodity, district)
  const series = data?.price.series ?? []
  return (
    <div className="cell" style={{ alignItems: 'flex-start', flexWrap: 'wrap' }}>
      <span className="icon-tile" aria-hidden><CropPicture crop={picture(price.commodity)} /></span>
      <div className="grow stack" style={{ gap: 4 }}>
        <div className="row between" style={{ alignItems: 'baseline' }}>
          <b>{pick(price.label)}</b>
          {price.latest
            ? <span className="price-big">৳{num(price.latest.price_per_kg)}<span className="sub small">/{t('কেজি', 'kg')}</span></span>
            : <span className="sub">{t('দর নেই', 'No price')}</span>}
        </div>
        <div className="row between" style={{ flexWrap: 'wrap', gap: 6 }}>
          <span className="row" style={{ gap: 10 }}>
            <TrendArrow pct={price.trend.d7_pct} label={t('৭ দিন', '7d')} />
            <TrendArrow pct={price.trend.d30_pct} label={t('৩০ দিন', '30d')} />
          </span>
          <Sparkline series={series} label={t(`${pick(price.label)}: গত ${num(series.length)} দিনের দর`, `${pick(price.label)}: prices over the last ${series.length} days`)} />
        </div>
        <div className="row" style={{ flexWrap: 'wrap', gap: 6 }}>
          <HintChip hint={price.hint} />
        </div>
        <span className="sub small">
          {scopeLabel(price.scope, price.district, t)}
          {price.latest?.date && ` · ${dateLabel(price.latest.date, lang)}`}
          {(price.cached || price.stale) && ` · 🕘 ${t('সংরক্ষিত', 'cached')}`}
        </span>
      </div>
    </div>
  )
}
