'use client'

import { use, useState } from 'react'
import { Empty, Skeletons } from '@/components/ui'
import { api, ApiError } from '@/lib/api'
import { useApp, useData } from '@/lib/app'
import { downloadIncentiveCsv, type Beneficiary, type Program } from '@/lib/incentives'

const STATUS: Record<Beneficiary['status'], { bn: string; en: string; color: string }> = {
  eligible: { bn: 'যোগ্য', en: 'Eligible', color: '#5a6463' },
  approved: { bn: 'অনুমোদিত', en: 'Approved', color: '#1f6fb2' },
  rejected: { bn: 'বাদ', en: 'Rejected', color: '#b3261e' },
  distributed: { bn: 'হস্তান্তরিত', en: 'Handed over', color: '#2e7d32' },
}

/** G1: approve eligible farmers in my area, then hand over with the farmer's SMS code. */
export default function ProgramPage({ params }: { params: Promise<{ id: string }> }) {
  const { id } = use(params)
  const { t, num, toast } = useApp()
  const { data, error, reload } = useData<{ program: Program; beneficiaries: Beneficiary[] }>(`/incentives/${id}`)
  const [picked, setPicked] = useState<number[]>([])
  const [filter, setFilter] = useState<Beneficiary['status'] | 'all'>('eligible')
  const [handover, setHandover] = useState<Beneficiary | null>(null)
  const [busy, setBusy] = useState(false)
  const [fail, setFail] = useState('')

  const act = async (fn: () => Promise<unknown>) => {
    setBusy(true)
    setFail('')
    try { await fn(); await reload() } catch (e) { setFail(e instanceof ApiError ? e.message : String(e)) } finally { setBusy(false) }
  }

  if (error) return <div className="page"><div className="notice warn" role="alert">{error}</div></div>
  if (!data) return <div className="page"><Skeletons n={4} /></div>
  const rows = data.beneficiaries.filter((b) => filter === 'all' || b.status === filter)
  const count = (s: Beneficiary['status']) => data.beneficiaries.filter((b) => b.status === s).length

  return (
    <div className="page">
      <h1 className="large-title">{t(data.program.name_bn, data.program.name_en)}</h1>
      <p className="sub">{data.program.items.map((i) => `${i.name_bn} ${num(i.qty)} ${i.unit}`).join(' · ')}</p>
      <div className="row" style={{ gap: 6, flexWrap: 'wrap', marginTop: 10 }}>
        {(['eligible', 'approved', 'distributed', 'rejected', 'all'] as const).map((s) => (
          <button key={s} className="btn small soft" aria-pressed={filter === s} onClick={() => { setFilter(s); setPicked([]) }}>
            {s === 'all' ? t('সব', 'All') : `${t(STATUS[s].bn, STATUS[s].en)} ${num(count(s))}`}
          </button>
        ))}
        <button className="btn small soft" onClick={() => downloadIncentiveCsv(data.program.id).catch((e) => toast((e as Error).message))}>⬇ CSV</button>
      </div>
      {fail && <div className="notice warn" role="alert" style={{ marginTop: 8 }}>{fail}</div>}

      {filter === 'eligible' && rows.length > 0 && (
        <div className="row" style={{ gap: 8, marginTop: 10 }}>
          <button className="btn small" disabled={busy || picked.length === 0} onClick={() => act(() => api(`/incentives/${id}/decide`, { body: { ids: picked, decision: 'approve' } }).then(() => setPicked([])))}>
            ✓ {t(`${num(picked.length)} জন অনুমোদন`, `Approve ${picked.length}`)}
          </button>
          <button className="btn small soft" onClick={() => setPicked(picked.length === rows.length ? [] : rows.map((r) => r.id))}>{picked.length === rows.length ? t('কোনোটি নয়', 'None') : t('সব বাছুন', 'Select all')}</button>
        </div>
      )}

      {rows.length === 0 && <Empty icon="🎁">{t('এই তালিকায় কেউ নেই।', 'Nobody in this list.')}</Empty>}
      <div className="stack" style={{ marginTop: 10 }}>
        {rows.map((b) => (
          <div key={b.id} className="card row between" style={{ gap: 10 }}>
            {b.status === 'eligible' && <input type="checkbox" aria-label={t(`${b.farmer} বাছুন`, `Select ${b.farmer}`)} checked={picked.includes(b.id)} onChange={(e) => setPicked(e.target.checked ? [...picked, b.id] : picked.filter((x) => x !== b.id))} />}
            <span className="grow">
              <b>{b.farmer}</b> <span className="small" style={{ color: STATUS[b.status].color, fontWeight: 600 }}>· {t(STATUS[b.status].bn, STATUS[b.status].en)}</span>
              <div className="sub small">{[b.village, b.union].filter(Boolean).join(', ')} · {num(b.acres)} {t('একর', 'acres')}{b.reason ? ` · ${b.reason}` : ''}</div>
              {b.flags.includes('new_land') && <div className="small" style={{ color: '#c27c0e' }}>⚠ {t('জমি কর্মসূচির ঠিক আগে যোগ করা হয়েছে — যাচাই করুন', 'Land added just before the program — check it')}</div>}
            </span>
            {b.status === 'approved' && <button className="btn small" onClick={() => setHandover(b)}>{t('হস্তান্তর', 'Hand over')}</button>}
            {b.status === 'eligible' && (
              <button className="btn small soft" disabled={busy} onClick={() => {
                const reason = window.prompt(t('বাদ দেওয়ার কারণ', 'Reason for rejecting'))
                if (reason?.trim()) act(() => api(`/incentives/${id}/decide`, { body: { ids: [b.id], decision: 'reject', reason } }))
              }}>{t('বাদ', 'Reject')}</button>
            )}
          </div>
        ))}
      </div>
      {handover && <Handover b={handover} onClose={() => setHandover(null)} onDone={async () => { setHandover(null); toast(t('হস্তান্তর নিশ্চিত হয়েছে', 'Handover confirmed')); await reload() }} />}
    </div>
  )
}

function Handover({ b, onClose, onDone }: { b: Beneficiary; onClose: () => void; onDone: () => void }) {
  const { t } = useApp()
  const [sent, setSent] = useState('')
  const [code, setCode] = useState('')
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')
  const run = async (fn: () => Promise<void>) => {
    setBusy(true)
    setError('')
    try { await fn() } catch (e) { setError(e instanceof ApiError ? e.message : String(e)) } finally { setBusy(false) }
  }
  return (
    <div className="card stack" role="dialog" aria-label={t('হস্তান্তর', 'Handover')} style={{ position: 'fixed', left: 12, right: 12, bottom: 90, zIndex: 50 }}>
      <b>{t(`${b.farmer}-কে হস্তান্তর`, `Hand over to ${b.farmer}`)}</b>
      <p className="sub small">{t('কৃষকের ফোনে কোড যাবে। জিনিস হাতে পেলে কৃষক কোডটি বলবেন।', 'A code goes to the farmer’s phone. They read it out once the items are in their hands.')}</p>
      {!sent && <button className="btn block" disabled={busy} onClick={() => run(async () => {
        const d = await api<{ dev_code?: string }>(`/incentive-beneficiaries/${b.id}/code`, { method: 'POST' })
        setSent(d.dev_code ? t(`কোড পাঠানো হয়েছে (ডেমো কোড: ${d.dev_code})`, `Code sent (demo code: ${d.dev_code})`) : t('কোড পাঠানো হয়েছে', 'Code sent'))
      })}>{busy ? '…' : t('কৃষককে কোড পাঠান', 'Send the farmer a code')}</button>}
      {sent && (
        <>
          <p className="small" role="status">{sent}</p>
          <input className="input" inputMode="numeric" maxLength={6} placeholder={t('কৃষকের বলা ৬ অঙ্কের কোড', '6-digit code from the farmer')} value={code} onChange={(e) => setCode(e.target.value.replace(/\D/g, ''))} />
          <button className="btn block" disabled={busy || code.length !== 6} onClick={() => run(async () => { await api(`/incentive-beneficiaries/${b.id}/distribute`, { body: { code } }); onDone() })}>{busy ? '…' : t('হস্তান্তর নিশ্চিত করুন', 'Confirm handover')}</button>
        </>
      )}
      {error && <div className="notice warn" role="alert">{error}</div>}
      <button className="btn soft block" onClick={onClose}>{t('বন্ধ', 'Close')}</button>
    </div>
  )
}
