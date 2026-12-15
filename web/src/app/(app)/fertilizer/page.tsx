'use client'

import { useEffect, useState } from 'react'
import { Empty, Skeletons, area as areaText, kg } from '@/components/ui'
import { useApp, useData } from '@/lib/app'
import type { Field } from '@/lib/types'
import { DECIMALS_PER_ACRE, DECIMALS_PER_BIGHA } from '@/lib/units'

type Item = { id: string; bn: string; en: string; kg: number; kg_per_acre: number; bags: number | null; when: 'basal' | 'split'; tk: number | null }
type Plan = { crop: string; season: string; acres: number; items: Item[]; urea_splits: { days_after_transplanting: number; kg: number }[]; estimated_tk: number; prices: { as_of: string; source: string }; source: string }
type Answer = { plan: Plan | null; crop: string | null; supported: { crop: string; season: string; bn: string; en: string }[]; note_bn: string; note_en: string }

/** F1: urea, TSP, potash… for one piece of land, from a cited BRRI/BARC table. */
export default function FertilizerPage() {
  const { t, num, pick, units } = useApp()
  const fields = useData<{ fields: Field[] }>('/fields')
  const [fieldId, setFieldId] = useState<string>('')
  const [choice, setChoice] = useState('rice:boro')
  const [manual, setManual] = useState('1')

  useEffect(() => { if (!fieldId && fields.data?.fields[0]) setFieldId(String(fields.data.fields[0].id)) }, [fields.data, fieldId])

  // A typed area is in the unit the farmer chose (bigha, decimal or acre).
  const typed = Number(manual) || 0
  const acres = units.area === 'bigha' ? (typed * DECIMALS_PER_BIGHA) / DECIMALS_PER_ACRE : units.area === 'decimal' ? typed / DECIMALS_PER_ACRE : typed
  const [crop, season] = choice.split(':')
  const query = fieldId
    ? `/fertilizer?field_id=${fieldId}&crop=${crop}&season=${season}`
    : acres > 0 ? `/fertilizer?acres=${acres}&crop=${crop}&season=${season}` : null
  const { data, error } = useData<Answer>(query)
  const unitLabel = units.area === 'bigha' ? t('বিঘা', 'bigha') : units.area === 'decimal' ? t('শতাংশ', 'decimal') : t('একর', 'acres')

  return (
    <div className="page">
      <h1 className="large-title">{t('সার হিসাব', 'Fertilizer calculator')}</h1>
      <p className="sub">{t('জমির মাপ অনুযায়ী কোন সার কত কেজি লাগবে। AI নয়, BRRI/BARC সুপারিশ থেকে।', 'How much of each fertilizer your land needs. From BRRI/BARC recommendations, not the AI.')}</p>

      <div className="card stack" style={{ marginTop: 14 }}>
        <label className="lbl" htmlFor="fert-field">{t('জমি', 'Land')}</label>
        <select id="fert-field" className="input" value={fieldId} onChange={(e) => setFieldId(e.target.value)}>
          {(fields.data?.fields ?? []).map((f) => <option key={f.id} value={f.id}>{f.name} · {areaText(f.area_acres, num, t)}</option>)}
          <option value="">{t('মাপ নিজে লিখব', 'I will type the size')}</option>
        </select>
        {!fieldId && (
          <>
            <label className="lbl" htmlFor="fert-area">{t(`জমির মাপ (${unitLabel})`, `Land size (${unitLabel})`)}</label>
            <input id="fert-area" className="input" inputMode="decimal" value={manual} onChange={(e) => setManual(e.target.value)} />
          </>
        )}
        <label className="lbl" htmlFor="fert-crop">{t('ফসল ও মৌসুম', 'Crop and season')}</label>
        <select id="fert-crop" className="input" value={choice} onChange={(e) => setChoice(e.target.value)}>
          {(data?.supported ?? [{ crop: 'rice', season: 'boro', bn: 'ধান — বোরো', en: 'Rice — Boro' }]).map((s) => <option key={`${s.crop}:${s.season}`} value={`${s.crop}:${s.season}`}>{t(s.bn, s.en)}</option>)}
        </select>
      </div>

      {error && <div className="notice warn" role="alert" style={{ marginTop: 12 }}>{error}</div>}
      {!data && !error && query && <Skeletons n={2} />}
      {data && !data.plan && (
        <Empty icon="🧪">{t('এই ফসলের জন্য যাচাই করা সুপারিশ এখনো যোগ হয়নি। আপনার উপসহকারী কৃষি কর্মকর্তার কাছ থেকে মাত্রা নিন।', 'No checked recommendation for this crop yet. Ask your Sub-Assistant Agriculture Officer for the dose.')}</Empty>
      )}
      {data?.plan && (
        <>
          <section className="card" style={{ marginTop: 14 }}>
            <h2>{t(`${areaText(data.plan.acres, num, t)} জমির জন্য`, `For ${areaText(data.plan.acres, num, t)}`)}</h2>
            <table style={{ width: "100%", marginTop: 8, borderCollapse: "collapse", fontSize: 14 }}>
              <thead><tr><th style={{ textAlign: 'left' }}>{t('সার', 'Fertilizer')}</th><th>{t('পরিমাণ', 'Amount')}</th><th>{t('বস্তা', 'Bags')}</th><th>{t('আনুমানিক দাম', 'Approx. cost')}</th></tr></thead>
              <tbody>
                {data.plan.items.map((i) => (
                  <tr key={i.id}>
                    <td><b>{t(i.bn, i.en)}</b><div className="sub small">{i.when === 'split' ? t('৩ ভাগে উপরি প্রয়োগ', 'top-dress in 3 parts') : t('শেষ চাষের সময়', 'at final land preparation')}</div></td>
                    <td style={{ textAlign: 'center' }}>{units.weight === 'maund' ? kg(i.kg, num, t) : `${num(i.kg)} ${t('কেজি', 'kg')}`}</td>
                    <td style={{ textAlign: 'center' }}>{i.bags === null ? '–' : num(i.bags)}</td>
                    <td style={{ textAlign: 'center' }}>{i.tk === null ? '–' : `৳${num(i.tk)}`}</td>
                  </tr>
                ))}
              </tbody>
            </table>
            <p className="small" style={{ marginTop: 8 }}><b>{t(`মোট প্রায় ৳${num(data.plan.estimated_tk)}`, `About ৳${num(data.plan.estimated_tk)} in total`)}</b> <span className="sub">{t(`(ইউরিয়া, টিএসপি, পটাশ; সরকারি দর ${data.plan.prices.as_of}, দোকানে বেশি হতে পারে)`, `(urea, TSP, potash; government rate ${data.plan.prices.as_of}, dealers may charge more)`)}</span></p>
          </section>

          {data.plan.urea_splits.length > 0 && (
            <section className="card" style={{ marginTop: 12 }}>
              <h2>{t('ইউরিয়া কখন দেবেন', 'When to apply urea')}</h2>
              <ol style={{ paddingLeft: 18, marginTop: 6 }}>
                {data.plan.urea_splits.map((s) => <li key={s.days_after_transplanting}>{t(`রোপণের ${num(s.days_after_transplanting)} দিন পর: ${num(s.kg)} কেজি`, `${s.days_after_transplanting} days after transplanting: ${s.kg} kg`)}</li>)}
              </ol>
            </section>
          )}

          <div className="notice" role="note" style={{ marginTop: 12 }}>
            <span>{pick({ bn: data.note_bn, en: data.note_en })} <span className="sub small">{t('সূত্র', 'Source')}: {data.plan.source}</span></span>
          </div>
        </>
      )}
    </div>
  )
}
