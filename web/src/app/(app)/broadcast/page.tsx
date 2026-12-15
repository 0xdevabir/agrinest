'use client'

import { useEffect, useState } from 'react'
import { Empty, dateLabel } from '@/components/ui'
import { api, ApiError } from '@/lib/api'
import { useApp, useData } from '@/lib/app'
import type { Crop } from '@/lib/types'

type Sent = { id: number; body: string; audience: { crop?: string | null; union?: string | null; risk?: string | null }; recipients: number; status: string; created_at: string }

/** G3: one advisory to every farmer in the officer's area, chosen by crop, union and risk. */
export default function BroadcastPage() {
  const { t, num, pick, lang, user, toast } = useApp()
  const catalog = useData<{ crops: Crop[] }>('/catalog')
  const history = useData<{ broadcasts: Sent[]; left_today: number }>(user?.role === 'officer' ? '/broadcasts' : null)
  const [crop, setCrop] = useState('')
  const [union, setUnion] = useState('')
  const [risk, setRisk] = useState('')
  const [body, setBody] = useState('')
  const [count, setCount] = useState<number | null>(null)
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')
  const filters = { crop: crop || null, union: union.trim() || null, risk: risk || null }

  // How many farmers the choices reach, before sending (the officer never sees who).
  useEffect(() => {
    if (user?.role !== 'officer') return
    const id = setTimeout(() => {
      api<{ recipients: number }>('/broadcasts/preview', { body: filters }).then((d) => setCount(d.recipients)).catch(() => setCount(null))
    }, 350)
    return () => clearTimeout(id)
    // eslint-disable-next-line react-hooks/exhaustive-deps -- filters is rebuilt each render from these three
  }, [crop, union, risk, user?.role])

  if (user?.role !== 'officer') return <div className="page"><Empty icon="📢">{t('শুধু কৃষি কর্মকর্তারা পরামর্শ পাঠাতে পারেন।', 'Only agriculture officers can send advisories.')}</Empty></div>

  const send = async () => {
    setBusy(true)
    setError('')
    try {
      const d = await api<{ broadcast: { recipients: number } }>('/broadcasts', { body: { ...filters, body } })
      toast(t(`${num(d.broadcast.recipients)} জন কৃষকের কাছে পাঠানো হচ্ছে`, `Sending to ${d.broadcast.recipients} farmers`))
      setBody('')
      history.reload()
    } catch (e) {
      setError(e instanceof ApiError ? e.message : String(e))
    } finally {
      setBusy(false)
    }
  }

  const left = history.data?.left_today

  return (
    <div className="page">
      <h1 className="large-title">{t('পরামর্শ পাঠান', 'Send an advisory')}</h1>
      <p className="sub">{t('আপনার এলাকার কৃষকদের অ্যাপে বার্তা যাবে, আর যারা SMS-এ সম্মতি দিয়েছেন তাদের SMS-ও।', 'Farmers in your area get it in the app; those who agreed to SMS also get a text.')}</p>

      <div className="card stack" style={{ marginTop: 14 }}>
        <label className="lbl" htmlFor="bc-crop">{t('ফসল', 'Crop')}</label>
        <select id="bc-crop" className="input" value={crop} onChange={(e) => setCrop(e.target.value)}>
          <option value="">{t('সব ফসল', 'All crops')}</option>
          {(catalog.data?.crops ?? []).map((c) => <option key={c.id} value={c.id}>{pick(c)}</option>)}
        </select>
        {user.officer_level !== 'union' && (
          <>
            <label className="lbl" htmlFor="bc-union">{t('ইউনিয়ন (খালি রাখলে পুরো এলাকা)', 'Union (empty for your whole area)')}</label>
            <input id="bc-union" className="input" value={union} onChange={(e) => setUnion(e.target.value)} />
          </>
        )}
        <label className="lbl" htmlFor="bc-risk">{t('কাদের', 'Who')}</label>
        <select id="bc-risk" className="input" value={risk} onChange={(e) => setRisk(e.target.value)}>
          <option value="">{t('সবাই', 'Everyone')}</option>
          <option value="health">{t('যাদের জমি জরুরি/চিকিৎসা দরকার', 'Land needing treatment')}</option>
          <option value="weather">{t('আবহাওয়া ঝুঁকিতে থাকা জমি', 'Land at weather risk')}</option>
        </select>
        <label className="lbl" htmlFor="bc-body">{t('বার্তা (বাংলায়, সর্বোচ্চ ৩০০ অক্ষর)', 'Message (in Bangla, up to 300 characters)')}</label>
        <textarea id="bc-body" className="input" rows={4} maxLength={300} value={body} onChange={(e) => setBody(e.target.value)} placeholder={t('যেমন: বোরো ধানে বাদামি গাছফড়িং দেখা যাচ্ছে। গোড়ার দিকে দেখুন, BRRI পরামর্শ মানুন।', 'e.g. Brown planthopper seen in Boro rice. Check the base of the plants and follow BRRI advice.')} />
        <p className="sub small">{t('রাসায়নিকের মাত্রা লিখলে BRRI/DAE সূত্র উল্লেখ করুন।', 'If you mention a chemical dose, cite BRRI/DAE.')} {num(body.length)}/300</p>
        {error && <div className="notice warn" role="alert">{error}</div>}
        <button className="btn block" disabled={busy || body.trim().length < 10 || !count || left === 0} onClick={send}>
          {busy ? '…' : count === null ? t('পাঠান', 'Send') : t(`${num(count)} জন কৃষককে পাঠান`, `Send to ${count} farmers`)}
        </button>
        {left !== undefined && <p className="sub small">{t(`আজ আরও ${num(left)}টি পাঠাতে পারবেন`, `${left} more today`)}</p>}
      </div>

      <h2 style={{ marginTop: 18 }}>{t('পাঠানো পরামর্শ', 'Sent advisories')}</h2>
      {(history.data?.broadcasts ?? []).length === 0 && <p className="sub">{t('এখনো কিছু পাঠানো হয়নি।', 'Nothing sent yet.')}</p>}
      <div className="stack">
        {(history.data?.broadcasts ?? []).map((b) => (
          <div key={b.id} className="card">
            <div className="sub small">{dateLabel(b.created_at, lang)} · {t(`${num(b.recipients)} জন`, `${b.recipients} farmers`)}{b.audience.crop ? ` · ${b.audience.crop}` : ''}{b.audience.union ? ` · ${b.audience.union}` : ''}</div>
            <p style={{ marginTop: 4 }}>{b.body}</p>
          </div>
        ))}
      </div>
    </div>
  )
}
