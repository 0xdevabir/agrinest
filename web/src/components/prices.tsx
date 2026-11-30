'use client'

import { useApp, useData } from '@/lib/app'
import type { PriceAction, PriceList, PriceScope, PriceSummary } from '@/lib/types'

/** GET /prices for a district (the user's own when omitted). Pages share the cached answer. */
export function usePrices(district?: string | null) {
  return useData<PriceList>(district ? `/prices?district=${encodeURIComponent(district)}` : '/prices')
}

/** One commodity with its daily series, for the sparkline. */
export function usePriceSeries(commodity: string, district?: string | null) {
  const q = `commodity=${encodeURIComponent(commodity)}${district ? `&district=${encodeURIComponent(district)}` : ''}`
  return useData<{ price: PriceSummary }>(`/prices?${q}`)
}

const ACTION_ICON: Record<PriceAction, string> = { sell: '✓', wait: '⏳', hold: '⏸', unknown: '?' }

/** The sell/hold/wait suggestion, coloured by what it says. */
export function HintChip({ hint }: { hint: PriceSummary['hint'] }) {
  const { pick } = useApp()
  return <span className={`hint ${hint.action}`}><span aria-hidden>{ACTION_ICON[hint.action] ?? '?'}</span>{pick(hint)}</span>
}

/** ▲ / ▼ / → with the percentage change; under ±1% counts as steady. */
export function TrendArrow({ pct, label }: { pct: number | null; label: string }) {
  const { t, num } = useApp()
  if (pct === null || !Number.isFinite(pct)) return <span className="trend flat">{label} –</span>
  const dir = pct >= 1 ? 'up' : pct <= -1 ? 'down' : 'flat'
  const arrow = dir === 'up' ? '▲' : dir === 'down' ? '▼' : '→'
  const said = dir === 'up' ? t('বেড়েছে', 'up') : dir === 'down' ? t('কমেছে', 'down') : t('স্থির', 'steady')
  return (
    <span className={`trend ${dir}`} title={`${label}: ${said}`}>
      {label} <span aria-hidden>{arrow}</span>{num(Math.abs(Math.round(pct * 10) / 10))}%<span className="sr-only"> {said}</span>
    </span>
  )
}

/** A tiny line of the last prices. Plain SVG: no chart library in the bundle. */
export function Sparkline({ series, label }: { series: { price_per_kg: number }[]; label: string }) {
  if (series.length < 2) return <span className="spark" aria-hidden />
  const values = series.map((s) => s.price_per_kg)
  const min = Math.min(...values)
  const max = Math.max(...values)
  const span = max - min || 1
  const w = 96
  const h = 32
  const d = values.map((v, i) => `${i ? 'L' : 'M'}${((i / (values.length - 1)) * w).toFixed(1)},${(h - 2 - ((v - min) / span) * (h - 4)).toFixed(1)}`).join(' ')
  const rising = values[values.length - 1] >= values[0]
  return (
    <svg className="spark" viewBox={`0 0 ${w} ${h}`} role="img" aria-label={label}>
      <path d={d} stroke={rising ? 'var(--healthy)' : 'var(--urgent)'} />
    </svg>
  )
}

/** Where the number comes from: this district, the whole country, or the reference table. */
export function scopeLabel(scope: PriceScope, district: string | null, t: (bn: string, en: string) => string) {
  if (scope === 'district') return t(`${district ?? ''} জেলার বাজার`, `${district ?? ''} district markets`)
  if (scope === 'national') return t('সারা দেশের গড় (এই জেলার দর নেই)', 'National average (no prices for this district)')
  return t('আনুমানিক সাধারণ দর (বাজারের তথ্য নেই)', 'Rough usual price (no market data)')
}

/** The market form's helper: today's price and what to do, for the crop being listed. */
export function PriceHint({ crop }: { crop: string }) {
  const { t, num } = useApp()
  const { data } = usePrices()
  const price = data?.prices.find((p) => p.commodity === crop)
  if (!price?.latest) return null
  return (
    <div className="card stack" style={{ gap: 6, padding: 12 }}>
      <div className="row between">
        <span className="sub small">{scopeLabel(price.scope, price.district, t)}</span>
        <b>৳{num(price.latest.price_per_kg)}/{t('কেজি', 'kg')}</b>
      </div>
      <div className="row between" style={{ flexWrap: 'wrap' }}>
        <HintChip hint={price.hint} />
        <TrendArrow pct={price.trend.d7_pct} label={t('৭ দিন', '7d')} />
      </div>
      {(price.cached || price.stale) && <span className="sub small">🕘 {t('সংরক্ষিত দর, সর্বশেষ হালনাগাদ নয়', 'Cached price, may not be current')}</span>}
    </div>
  )
}
