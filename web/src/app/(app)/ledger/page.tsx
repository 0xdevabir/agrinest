'use client'

import { useState } from 'react'
import { Empty, Skeletons, dateLabel } from '@/components/ui'
import { api, ApiError } from '@/lib/api'
import { useApp, useData } from '@/lib/app'
import type { Crop } from '@/lib/types'

type Entry = { id: number; kind: 'cost' | 'income'; category: string; amount_tk: number; note: string | null; spent_on: string }
type Cycle = {
  cycle_id: number; crop: string; field: string | null; status: string; sown_on: string | null
  cost_tk: number; income_tk: number; market_income_tk: number; profit_tk: number; profit_per_bigha_tk: number | null
  costs_by_category: Record<string, number>; entries: Entry[]
}

const LABELS: Record<string, { bn: string; en: string }> = {
  seed: { bn: 'বীজ', en: 'Seed' }, fertilizer: { bn: 'সার', en: 'Fertilizer' }, pesticide: { bn: 'কীটনাশক', en: 'Pesticide' },
  irrigation: { bn: 'সেচ', en: 'Irrigation' }, labour: { bn: 'শ্রমিক', en: 'Labour' }, machinery: { bn: 'যন্ত্র ভাড়া', en: 'Machinery' },
  land_rent: { bn: 'জমি বর্গা/ভাড়া', en: 'Land rent' }, transport: { bn: 'পরিবহন', en: 'Transport' }, other: { bn: 'অন্যান্য', en: 'Other' },
  sale: { bn: 'ফসল বিক্রি', en: 'Crop sale' }, by_product: { bn: 'খড়/উপজাত', en: 'Straw/by-product' },
}

/** F2: farm diary. Costs and income per season; profit per bigha; AgriNest deals count automatically. */
export default function LedgerPage() {
  const { t, num, lang, user, pick } = useApp()
  const { data, error, reload } = useData<{ cycles: Cycle[]; categories: { cost: string[]; income: string[] } }>(user?.role === 'farmer' ? '/ledger' : null)
  const catalog = useData<{ crops: Crop[] }>('/catalog')
  const cropName = (id: string) => { const c = catalog.data?.crops.find((x) => x.id === id); return c ? pick(c) : id }
  const money = (v: number) => `${v < 0 ? '−' : ''}৳${num(Math.abs(v))}`
  const [open, setOpen] = useState<number | null>(null)

  if (user && user.role !== 'farmer') return <div className="page"><Empty icon="📒">{t('খাতা শুধু কৃষকের জন্য।', 'The farm diary is for farmers.')}</Empty></div>

  return (
    <div className="page">
      <h1 className="large-title">{t('খরচ-আয়ের খাতা', 'Farm diary')}</h1>
      <p className="sub">{t('প্রতি মৌসুমের খরচ আর আয় লিখুন, বিঘা প্রতি লাভ দেখুন। অ্যাপে করা বিক্রি নিজে থেকেই যোগ হয়, আর কৃষি পাসপোর্টে যায়।', 'Write down each season’s costs and income and see profit per bigha. Sales made in the app are added for you and go into your Krishi Passport.')}</p>
      {error && <div className="notice warn" role="alert">{error}</div>}
      {!data && !error && <Skeletons n={3} />}
      {data?.cycles.length === 0 && <Empty icon="📒">{t('আগে জমিতে ফসল লাগান, তারপর খরচ লিখুন।', 'Plant a crop on your land first, then add costs.')}</Empty>}
      <div className="stack" style={{ marginTop: 12 }}>
        {data?.cycles.map((c) => (
          <section key={c.cycle_id} className="card">
            <button className="row between" style={{ width: '100%', background: 'none', border: 0, padding: 0, textAlign: 'left', font: 'inherit', color: 'inherit' }} onClick={() => setOpen(open === c.cycle_id ? null : c.cycle_id)} aria-expanded={open === c.cycle_id}>
              <span className="grow">
                <b>{c.field} · {cropName(c.crop)}</b>
                <div className="sub small">{c.sown_on ? dateLabel(c.sown_on, lang) : ''} · {t('খরচ', 'cost')} ৳{num(c.cost_tk)} · {t('আয়', 'income')} ৳{num(c.income_tk)}</div>
              </span>
              <span style={{ textAlign: 'right' }}>
                <b style={{ color: c.profit_tk >= 0 ? '#2e7d32' : '#b3261e' }}>{money(c.profit_tk)}</b>
                {c.profit_per_bigha_tk !== null && <div className="sub small">{t(`বিঘায় ${money(c.profit_per_bigha_tk)}`, `${money(c.profit_per_bigha_tk)}/bigha`)}</div>}
              </span>
            </button>
            {open === c.cycle_id && <CycleDetail c={c} categories={data.categories} onChange={reload} />}
          </section>
        ))}
      </div>
    </div>
  )
}

function CycleDetail({ c, categories, onChange }: { c: Cycle; categories: { cost: string[]; income: string[] }; onChange: () => Promise<void> }) {
  const { t, num, lang } = useApp()
  const [kind, setKind] = useState<'cost' | 'income'>('cost')
  const [category, setCategory] = useState('seed')
  const [amount, setAmount] = useState('')
  const [note, setNote] = useState('')
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')
  const label = (k: string) => t(LABELS[k]?.bn ?? k, LABELS[k]?.en ?? k)

  const run = async (fn: () => Promise<unknown>) => {
    setBusy(true)
    setError('')
    try { await fn(); await onChange() } catch (e) { setError(e instanceof ApiError ? e.message : String(e)) } finally { setBusy(false) }
  }

  return (
    <div className="stack" style={{ marginTop: 10 }}>
      {c.market_income_tk > 0 && <p className="small">✅ {t(`AgriNest-এ বিক্রি: ৳${num(c.market_income_tk)} (যাচাই করা)`, `Sold on AgriNest: ৳${c.market_income_tk} (verified)`)}</p>}
      <div className="row" style={{ gap: 6 }}>
        <select className="input" style={{ width: 110, flex: 'none' }} aria-label={t('ধরন', 'Type')} value={kind} onChange={(e) => { const k = e.target.value as 'cost' | 'income'; setKind(k); setCategory(categories[k][0]) }}>
          <option value="cost">{t('খরচ', 'Cost')}</option>
          <option value="income">{t('আয়', 'Income')}</option>
        </select>
        <select className="input grow" style={{ minWidth: 0 }} aria-label={t('খাত', 'Category')} value={category} onChange={(e) => setCategory(e.target.value)}>
          {categories[kind].map((k) => <option key={k} value={k}>{label(k)}</option>)}
        </select>
      </div>
      <div className="row" style={{ gap: 6 }}>
        <input className="input" style={{ width: 120 }} inputMode="decimal" placeholder={t('টাকা', 'Taka')} aria-label={t('টাকা', 'Taka')} value={amount} onChange={(e) => setAmount(e.target.value)} />
        <input className="input grow" placeholder={t('নোট (ঐচ্ছিক)', 'Note (optional)')} aria-label={t('নোট', 'Note')} maxLength={200} value={note} onChange={(e) => setNote(e.target.value)} />
      </div>
      {error && <div className="notice warn" role="alert">{error}</div>}
      <button className="btn block" disabled={busy || !(Number(amount) > 0)} onClick={() => run(async () => {
        await api('/ledger', { body: { crop_cycle_id: c.cycle_id, kind, category, amount_tk: Number(amount), note: note || null } })
        setAmount('')
        setNote('')
      })}>{busy ? '…' : t('যোগ করুন', 'Add')}</button>
      {c.entries.map((e) => (
        <div key={e.id} className="row between small">
          <span>{dateLabel(e.spent_on, lang)} · {label(e.category)}{e.note ? ` · ${e.note}` : ''}</span>
          <span className="row" style={{ gap: 8 }}>
            <b style={{ color: e.kind === 'income' ? '#2e7d32' : undefined }}>{e.kind === 'income' ? '+' : '−'}৳{num(e.amount_tk)}</b>
            <button className="link" aria-label={t('মুছুন', 'Delete')} disabled={busy} onClick={() => run(() => api(`/ledger/${e.id}`, { method: 'DELETE' }))}>✕</button>
          </span>
        </div>
      ))}
    </div>
  )
}
