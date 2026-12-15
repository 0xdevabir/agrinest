'use client'

import Link from 'next/link'
import { useState } from 'react'
import { Empty, Skeletons } from '@/components/ui'
import { api, ApiError } from '@/lib/api'
import { useApp, useData } from '@/lib/app'
import type { Program } from '@/lib/incentives'
import type { Crop } from '@/lib/types'

type OfficerList = { programs: Program[]; can_create: boolean }
type FarmerList = { entitlements: (Program & { status: string; distributed_at: string | null })[] }

const STATUS: Record<string, { bn: string; en: string }> = {
  eligible: { bn: 'যোগ্য, অনুমোদনের অপেক্ষায়', en: 'Eligible, awaiting approval' },
  approved: { bn: 'অনুমোদিত — বিতরণ কেন্দ্রে যান', en: 'Approved — collect at the distribution point' },
  rejected: { bn: 'বাদ দেওয়া হয়েছে', en: 'Not approved' },
  distributed: { bn: 'হাতে পেয়েছেন', en: 'Received' },
}

/** G1: incentive programs (officers) or what the farmer is entitled to (farmers). */
export default function IncentivesPage() {
  const { t, num, user } = useApp()
  const farmer = user?.role === 'farmer'
  const officer = useData<OfficerList>(farmer ? null : '/incentives')
  const own = useData<FarmerList>(farmer ? '/incentives' : null)
  const [creating, setCreating] = useState(false)

  if (farmer) {
    return (
      <div className="page">
        <h1 className="large-title">{t('সরকারি প্রণোদনা', 'Government incentives')}</h1>
        <p className="sub">{t('আপনার জমি অনুযায়ী যে সহায়তা পাওয়ার কথা। বিতরণের সময় SMS-এ আসা কোড শুধু জিনিস হাতে পেলে বলবেন।', 'Support your land qualifies for. Read out the SMS code only once the items are in your hands.')}</p>
        {!own.data && <Skeletons n={2} />}
        {own.data?.entitlements.length === 0 && <Empty icon="🎁">{t('এখন কোনো প্রণোদনা নেই।', 'No incentives right now.')}</Empty>}
        <div className="stack" style={{ marginTop: 12 }}>
          {own.data?.entitlements.map((e) => (
            <div key={e.id} className="card">
              <b>{t(e.name_bn, e.name_en)}</b>
              <div className="sub small">{e.items.map((i) => `${t(i.name_bn, i.name_en || i.name_bn)} ${num(i.qty)} ${i.unit}`).join(' · ')}</div>
              <div style={{ marginTop: 6, fontWeight: 600 }}>{t(STATUS[e.status]?.bn ?? e.status, STATUS[e.status]?.en ?? e.status)}</div>
            </div>
          ))}
        </div>
      </div>
    )
  }

  return (
    <div className="page">
      <h1 className="large-title">{t('প্রণোদনা বিতরণ', 'Incentive distribution')}</h1>
      <p className="sub">{t('যোগ্য কৃষকের তালিকা জমির রেকর্ড থেকে আসে। হস্তান্তর গণ্য হয় কৃষকের ফোনে আসা কোড দিলে।', 'Eligible farmers come from the land record. A handover counts only with the code sent to the farmer’s phone.')}</p>
      {officer.data?.can_create && !creating && <button className="btn block" style={{ marginTop: 12 }} onClick={() => setCreating(true)}>+ {t('নতুন কর্মসূচি', 'New program')}</button>}
      {creating && <CreateProgram onDone={() => { setCreating(false); officer.reload() }} />}
      {!officer.data && !officer.error && <Skeletons n={3} />}
      {officer.data?.programs.length === 0 && <Empty icon="🎁">{t('এখনো কোনো কর্মসূচি নেই।', 'No programs yet.')}</Empty>}
      <div className="stack" style={{ marginTop: 12 }}>
        {officer.data?.programs.map((p) => (
          <Link key={p.id} href={`/incentives/${p.id}`} className="card row between">
            <span className="grow">
              <b>{t(p.name_bn, p.name_en)}</b>
              <div className="sub small">{p.upazila ?? p.district ?? t('সারা দেশ', 'Nationwide')} · {t('পেয়েছেন', 'received')} {num(p.counts?.distributed ?? 0)}/{num(p.counts?.approved ?? 0)} · {t('যোগ্য', 'eligible')} {num(p.counts?.eligible ?? 0)}</div>
            </span>
            <span aria-hidden>›</span>
          </Link>
        ))}
      </div>
    </div>
  )
}

function CreateProgram({ onDone }: { onDone: () => void }) {
  const { t, pick } = useApp()
  const catalog = useData<{ crops: Crop[] }>('/catalog')
  const [form, setForm] = useState({ name_bn: '', crop: 'rice', upazila: '', max_acres: '2.5', item: '', qty: '', unit: 'kg' })
  const [error, setError] = useState('')
  const [busy, setBusy] = useState(false)
  const set = (k: keyof typeof form) => (e: { target: { value: string } }) => setForm({ ...form, [k]: e.target.value })

  const save = async () => {
    setBusy(true)
    setError('')
    try {
      await api('/incentives', { body: {
        name_bn: form.name_bn, crop: form.crop, upazila: form.upazila || null, max_acres: form.max_acres ? Number(form.max_acres) : null,
        items: [{ name_bn: form.item, qty: Number(form.qty), unit: form.unit }],
      } })
      onDone()
    } catch (e) {
      setError(e instanceof ApiError ? e.message : String(e))
    } finally {
      setBusy(false)
    }
  }

  return (
    <div className="card stack" style={{ marginTop: 12 }}>
      <label className="lbl" htmlFor="ip-name">{t('কর্মসূচির নাম', 'Program name')}</label>
      <input id="ip-name" className="input" value={form.name_bn} onChange={set('name_bn')} placeholder={t('যেমন: বোরো বীজ প্রণোদনা ২০২৬', 'e.g. Boro seed incentive 2026')} />
      <label className="lbl" htmlFor="ip-crop">{t('ফসল', 'Crop')}</label>
      <select id="ip-crop" className="input" value={form.crop} onChange={set('crop')}>{(catalog.data?.crops ?? []).map((c) => <option key={c.id} value={c.id}>{pick(c)}</option>)}</select>
      <label className="lbl" htmlFor="ip-upazila">{t('উপজেলা (খালি রাখলে পুরো জেলা)', 'Upazila (empty for the whole district)')}</label>
      <input id="ip-upazila" className="input" value={form.upazila} onChange={set('upazila')} />
      <label className="lbl" htmlFor="ip-max">{t('সর্বোচ্চ জমি (একর) — ক্ষুদ্র/প্রান্তিক কৃষকের জন্য', 'Largest land (acres) — for small and marginal farmers')}</label>
      <input id="ip-max" className="input" inputMode="decimal" value={form.max_acres} onChange={set('max_acres')} />
      <label className="lbl" htmlFor="ip-item">{t('কী দেওয়া হবে', 'What is given')}</label>
      <div className="row">
        <input id="ip-item" className="input grow" placeholder={t('ধান বীজ', 'Rice seed')} value={form.item} onChange={set('item')} />
        <input className="input" style={{ width: 80 }} inputMode="decimal" aria-label={t('পরিমাণ', 'Quantity')} placeholder="5" value={form.qty} onChange={set('qty')} />
        <input className="input" style={{ width: 70 }} aria-label={t('একক', 'Unit')} value={form.unit} onChange={set('unit')} />
      </div>
      {error && <div className="notice warn" role="alert">{error}</div>}
      <button className="btn block" disabled={busy || !form.name_bn.trim() || !form.item.trim() || !(Number(form.qty) > 0)} onClick={save}>{busy ? '…' : t('কর্মসূচি খুলুন ও যোগ্য তালিকা বানান', 'Open the program and list eligible farmers')}</button>
    </div>
  )
}
