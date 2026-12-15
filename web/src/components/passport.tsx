'use client'

import qrcode from 'qrcode-generator'
import { useMemo } from 'react'
import { useApp } from '@/lib/app'
import type { Localized, Passport, PassportPurpose, PassportScope, PassportScore } from '@/lib/types'

export const PURPOSE: Record<PassportPurpose, Localized> = {
  loan: { bn: 'ঋণ', en: 'Loan' },
  insurance: { bn: 'বিমা', en: 'Insurance' },
  buyer: { bn: 'ক্রেতা', en: 'Buyer' },
}

export const SCOPE: Record<PassportScope, Localized> = {
  summary: { bn: 'সারাংশ (উপজেলা পর্যন্ত)', en: 'Summary (upazila level)' },
  summary_map: { bn: 'সারাংশ + জমির ম্যাপ', en: 'Summary + field map' },
}

const BAND: Record<PassportScore['band'], Localized & { color: string }> = {
  strong: { bn: 'শক্ত রেকর্ড', en: 'Strong record', color: '#2e6b38' },
  good: { bn: 'ভালো রেকর্ড', en: 'Good record', color: '#4f7f3a' },
  building: { bn: 'রেকর্ড গড়ে উঠছে', en: 'Record building', color: '#7a5600' },
  thin: { bn: 'রেকর্ড কম', en: 'Thin record', color: '#9a4a0f' },
}

const NOT_USED: Record<string, Localized> = {
  name: { bn: 'নাম', en: 'name' },
  gender: { bn: 'লিঙ্গ', en: 'gender' },
  age: { bn: 'বয়স', en: 'age' },
  religion: { bn: 'ধর্ম', en: 'religion' },
  ethnicity: { bn: 'জাতিসত্তা', en: 'ethnicity' },
  phone: { bn: 'ফোন', en: 'phone' },
  village: { bn: 'গ্রাম', en: 'village' },
  farm_size: { bn: 'জমির আকার', en: 'farm size' },
  exact_location: { bn: 'সঠিক অবস্থান', en: 'exact location' },
}

const VERDICT: Record<string, Localized> = {
  healthy: { bn: 'সুস্থ', en: 'Healthy' },
  watch: { bn: 'নজরে', en: 'Watch' },
  treat: { bn: 'চিকিৎসা', en: 'Treat' },
  urgent: { bn: 'জরুরি', en: 'Urgent' },
}

/** QR code drawn as one SVG path (no innerHTML). */
export function QrCode({ value, size = 168, label }: { value: string; size?: number; label: string }) {
  const { d, n } = useMemo(() => {
    const qr = qrcode(0, 'M')
    qr.addData(value)
    qr.make()
    const count = qr.getModuleCount()
    let path = ''
    for (let r = 0; r < count; r++) for (let c = 0; c < count; c++) if (qr.isDark(r, c)) path += `M${c + 4} ${r + 4}h1v1h-1z`
    return { d: path, n: count + 8 }
  }, [value])
  return (
    <svg className="qr" width={size} height={size} viewBox={`0 0 ${n} ${n}`} role="img" aria-label={label} shapeRendering="crispEdges">
      <rect width={n} height={n} fill="#fff" />
      <path d={d} fill="#000" />
    </svg>
  )
}

export function ScoreCard({ score }: { score: PassportScore }) {
  const { t, pick, num } = useApp()
  const band = BAND[score.band]
  return (
    <section className="card pp-score">
      <div className="row" style={{ alignItems: 'flex-start' }}>
        <div className="grow">
          <h2 style={{ marginBottom: 4 }}>{t('খামার নির্ভরযোগ্যতা স্কোর', 'Farm Reliability Score')}</h2>
          <p className="sub small" style={{ margin: 0 }}>{pick(score.method)}</p>
        </div>
        <div className="pp-total" style={{ color: band.color }}>
          <b>{num(score.total)}</b><span>/{num(100)}</span>
          <div className="small" style={{ fontWeight: 600 }}>{pick(band)}</div>
        </div>
      </div>
      <ul className="pp-components">
        {score.components.map((c) => (
          <li key={c.id}>
            <div className="row" style={{ justifyContent: 'space-between' }}>
              <b style={{ fontWeight: 600 }}>{pick(c.label)}</b>
              <span className="small">{num(Math.round(c.points * 10) / 10)} / {num(c.weight)}</span>
            </div>
            <div className="progress" aria-hidden><i style={{ width: `${Math.max(0, Math.min(100, c.score))}%`, background: c.has_data ? band.color : 'var(--ink-2)' }} /></div>
            <div className="sub small">{pick(c.explain)}</div>
            <div className="small" style={{ fontWeight: 500 }}>{pick(c.detail)}{!c.has_data && ` · ${t('তথ্য নেই, নিরপেক্ষ নম্বর', 'no data, neutral score')}`}</div>
          </li>
        ))}
      </ul>
      <p className="sub small" style={{ margin: '10px 0 0' }}>
        {t('স্কোরে ব্যবহার করা হয়নি: ', 'Not used in the score: ')}
        {score.not_used.map((k) => pick(NOT_USED[k] ?? { bn: k, en: k })).join(', ')}
      </p>
    </section>
  )
}

export function Disclaimer({ text }: { text: Localized }) {
  const { pick } = useApp()
  return <div className="notice warn pp-disclaimer" role="note"><b aria-hidden>!</b><span>{pick(text)}</span></div>
}

/** The record itself: identity, land, seasons, history, care and market. Used by the farmer's page and the public page. */
export function PassportBody({ p }: { p: Passport }) {
  const { t, pick, num, lang } = useApp()
  const date = (iso: string | null) => (iso ? new Date(iso).toLocaleDateString(lang === 'bn' ? 'bn-BD' : 'en-GB', { day: 'numeric', month: 'short', year: 'numeric' }) : '–')
  const taka = (v: number) => `৳${num(v.toLocaleString('en-IN'))}`
  const kgs = (v: number) => (v >= 1000 ? `${num(Math.round(v / 100) / 10)} ${t('টন', 't')}` : `${num(v)} ${t('কেজি', 'kg')}`)
  const vb = p.farmer.verified_by
  const verdicts = Object.entries(p.care.verdicts)

  return (
    <>
      <section className="card">
        <h2>{t('পরিচয়', 'Identity')}</h2>
        <dl className="facts">
          <dt>{t('নাম', 'Name')}</dt><dd>{p.farmer.name}</dd>
          <dt>{t('এলাকা', 'Area')}</dt><dd>{[p.farmer.upazila, p.farmer.district].filter(Boolean).join(', ') || '–'}</dd>
          {p.farmer.member_since && <><dt>{t('সদস্য', 'Member since')}</dt><dd>{num(p.farmer.member_since)}</dd></>}
        </dl>
        {(vb.agent || vb.officers.length > 0) && (
          <div className="pp-verified">
            <span className="pill" style={{ background: 'var(--tint)', color: 'var(--sage)' }}>✓ {t('যাচাই করেছেন', 'Verified by')}</span>
            <div className="small">
              {vb.officers.map((o) => `${o.name}${o.organization ? ` (${o.organization})` : ''}, ${num(o.reviews)} ${t('টি রিভিউ', o.reviews === 1 ? 'review' : 'reviews')}`).join('; ')}
              {vb.agent && <>{vb.officers.length > 0 && '; '}{t('মাঠ এজেন্ট', 'Field agent')}: {vb.agent.name}</>}
            </div>
          </div>
        )}
      </section>

      <section className="card">
        <h2>{t('জমি', 'Land')}</h2>
        <div className="tiles four" style={{ marginTop: 0 }}>
          <div className="tile"><span className="sub small">{t('জমি', 'Plots')}</span><b>{num(p.land.fields)}</b></div>
          <div className="tile"><span className="sub small">{t('শতাংশ', 'Decimal')}</span><b>{num(p.land.area.decimal)}</b></div>
          <div className="tile"><span className="sub small">{t('বিঘা', 'Bigha')}</span><b>{num(p.land.area.bigha)}</b></div>
          <div className="tile"><span className="sub small">{t('হেক্টর', 'Hectare')}</span><b>{num(p.land.area.hectare)}</b></div>
        </div>
        {p.land.seasons.length > 0 && (
          <>
            <h3 className="pp-h3">{t('মৌসুম অনুযায়ী ফসল', 'Crops by season')}</h3>
            <ul className="log">
              {p.land.seasons.map((s) => (
                <li key={s.id}><b style={{ fontWeight: 600, minWidth: 120 }}>{pick(s)}</b><span className="grow">{s.crops.map((c) => pick(p.history.cycles.find((h) => h.crop === c)?.name) || c).join(', ')}</span></li>
              ))}
            </ul>
          </>
        )}
        {p.scope === 'summary_map' && p.land.plots.some((pl) => pl.map) && (
          <>
            <h3 className="pp-h3">{t('জমির অবস্থান', 'Field locations')}</h3>
            <ul className="log">
              {p.land.plots.map((pl, i) => (
                <li key={i}>
                  <span className="grow"><b style={{ fontWeight: 600 }}>{pl.name}</b> <span className="sub small">{num(pl.area_decimal)} {t('শতাংশ', 'decimal')}</span></span>
                  {pl.map && <a className="small" href={`https://www.openstreetmap.org/?mlat=${pl.map.center.lat}&mlon=${pl.map.center.lng}#map=16/${pl.map.center.lat}/${pl.map.center.lng}`} target="_blank" rel="noopener noreferrer">{num(pl.map.center.lat)}, {num(pl.map.center.lng)}</a>}
                </li>
              ))}
            </ul>
          </>
        )}
      </section>

      <section className="card">
        <h2>{t('ফসলের ইতিহাস', 'Crop history')}</h2>
        {p.history.cycles.length === 0 ? <p className="sub">{t('এখনো কোনো ফসলের রেকর্ড নেই।', 'No crop records yet.')}</p> : (
          <div className="table-wrap">
            <table>
              <thead>
                <tr>
                  <th>{t('ফসল', 'Crop')}</th><th>{t('মৌসুম', 'Season')}</th><th>{t('কাটা', 'Harvested')}</th>
                  <th>{t('আনুমানিক', 'Estimate')}</th><th>{t('প্রকৃত', 'Actual')}</th><th>{t('অনুপাত', 'Ratio')}</th>
                </tr>
              </thead>
              <tbody>
                {p.history.cycles.map((c, i) => (
                  <tr key={i}>
                    <td>{pick(c.name)}{c.variety && <div className="sub small">{c.variety}</div>}</td>
                    <td>{pick(c.season)}</td>
                    <td>{c.status === 'harvested' ? date(c.harvested_on) : t('চলছে', 'Growing')}</td>
                    <td>{c.estimate_kg !== null ? kgs(c.estimate_kg) : '–'}<div className="sub small">{c.baseline === 'district' ? t('জেলার গড়', 'district avg') : t('জাতীয় গড়', 'national avg')}</div></td>
                    <td>{c.actual_kg !== null ? kgs(c.actual_kg) : '–'}</td>
                    <td><b>{c.ratio !== null ? `${num(Math.round(c.ratio * 100))}%` : '–'}</b></td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
        {p.history.avg_ratio !== null && (
          <p className="small" style={{ margin: '10px 0 0' }}>
            {t('গড়ে আনুমানিক ফলনের', 'On average')} <b>{num(Math.round(p.history.avg_ratio * 100))}%</b> {t('পেয়েছেন', 'of the estimate was harvested')} ({num(p.history.harvested)} {t('টি ফসল', 'harvests')})
          </p>
        )}
      </section>

      <section className="card">
        <h2>{t('ফসলের যত্ন', 'Care record')}</h2>
        <dl className="facts">
          <dt>{t('স্ক্যান', 'Scans')}</dt><dd>{num(p.care.scans)}</dd>
          <dt>{t('কর্মকর্তা যাচাই করেছেন', 'Officer reviewed')}</dt><dd>{num(p.care.reviewed)}{verdicts.length > 0 && <span className="sub"> ({verdicts.map(([v, n]) => `${pick(VERDICT[v] ?? { bn: v, en: v })} ${num(n)}`).join(', ')})</span>}</dd>
          <dt>{t('পরামর্শ পালন', 'Guidance done')}</dt><dd>{p.care.guidance ? `${num(p.care.guidance_done)}/${num(p.care.guidance)} (${num(p.care.guidance_done_pct ?? 0)}%)` : '–'}</dd>
          {p.care.median_response_days !== null && <><dt>{t('সাড়া দেওয়ার সময় (মধ্যমা)', 'Median response')}</dt><dd>{num(p.care.median_response_days)} {t('দিন', 'days')}</dd></>}
        </dl>
      </section>

      <section className="card">
        <h2>{t('বাজারে বিক্রি', 'Market sales')}</h2>
        <div className="tiles" style={{ marginTop: 0 }}>
          <div className="tile"><span className="sub small">{t('চুক্তি', 'Deals')}</span><b>{num(p.market.deals)}</b></div>
          <div className="tile"><span className="sub small">{t('পরিমাণ', 'Volume')}</span><b>{kgs(p.market.volume_kg)}</b></div>
          <div className="tile"><span className="sub small">{t('মোট টাকা', 'Total Taka')}</span><b>{taka(p.market.total_taka)}</b></div>
        </div>
      </section>

      {p.ledger && (
        <section className="card">
          <h2>{t('খরচ-আয়ের খাতা', 'Farm diary')}</h2>
          <div className="tiles" style={{ marginTop: 0 }}>
            <div className="tile"><span className="sub small">{t('মৌসুম', 'Seasons')}</span><b>{num(p.ledger.cycles_recorded)}</b></div>
            <div className="tile"><span className="sub small">{t('খরচ', 'Costs')}</span><b>{taka(p.ledger.cost_tk)}</b></div>
            <div className="tile"><span className="sub small">{t('আয়', 'Income')}</span><b>{taka(p.ledger.income_tk)}</b></div>
            <div className="tile"><span className="sub small">{t('লাভ', 'Profit')}</span><b>{taka(p.ledger.profit_tk)}</b></div>
          </div>
          <p className="sub small">{t(`খরচ কৃষকের লেখা; ${taka(p.ledger.verified_income_tk)} আয় AgriNest-এর চুক্তি থেকে যাচাই করা।`, `Costs are written by the farmer; ${taka(p.ledger.verified_income_tk)} of income is verified from AgriNest deals.`)}</p>
        </section>
      )}
    </>
  )
}

/** Passport-only styles, kept here so globals.css stays untouched; includes the print layout. */
export function PassportStyles() {
  return (
    <style>{`
.pp-grid { display: grid; gap: 12px; margin-top: 14px; }
.pp-col { display: grid; gap: 12px; min-width: 0; align-content: start; }
.pp-col > .card h2, .pp-col > section h2 { margin-top: 0; }
.pp-col .card .tile:not(:first-child) { background: var(--paper); }
.pp-total { text-align: right; flex: none; }
.pp-total b { font-size: 44px; font-weight: 700; letter-spacing: -0.03em; line-height: 1; }
.pp-total span { font-size: 16px; color: var(--ink-2); }
.pp-components { list-style: none; margin: 14px 0 0; padding: 0; display: grid; gap: 14px; }
.pp-components li { display: grid; gap: 4px; }
.pp-verified { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; margin-top: 12px; padding-top: 12px; border-top: 1px solid var(--line); }
.pp-h3 { font-size: 15px; font-weight: 600; margin: 14px 0 4px; }
.pp-disclaimer span { line-height: 1.5; }
.pp-hash { font-family: ui-monospace, Menlo, monospace; font-size: 12px; overflow-wrap: anywhere; color: var(--ink-2); }
.pp-share { display: grid; gap: 8px; padding: 12px 0; border-bottom: 1px solid var(--line); }
.pp-share:last-child { border-bottom: 0; }
.pp-qr { display: flex; justify-content: center; padding: 8px; background: #fff; border-radius: 12px; width: fit-content; }
.pp-wrap { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; }
@media (min-width: 960px) { .pp-grid.two { grid-template-columns: minmax(0, 1fr) 360px; align-items: start; } }
@media print {
  body { background: #fff !important; }
  .no-print, .tabbar, .toast { display: none !important; }
  .page { padding: 0 !important; max-width: none !important; }
  .card { break-inside: avoid; border: 1px solid #ccc; }
  .pp-grid.two { grid-template-columns: 1fr; }
  .table-wrap table { min-width: 0 !important; }
  .table-wrap th, .table-wrap td { white-space: normal; padding: 6px 8px; }
  .table-wrap :is(thead, tbody) > tr > :first-child { position: static; }
}
`}</style>
  )
}
