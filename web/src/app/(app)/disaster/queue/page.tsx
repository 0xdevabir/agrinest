'use client'

import Link from 'next/link'
import { useSearchParams } from 'next/navigation'
import { Suspense, useEffect, useState } from 'react'
import { DAMAGE_EMOJI, StatusFlag } from '@/components/disaster'
import { CachedBadge } from '@/components/network'
import { Empty, Segmented, Skeletons, dateLabel, kg } from '@/components/ui'
import { api } from '@/lib/api'
import { useApp, useData } from '@/lib/app'
import { fetchBlob, taka } from '@/lib/disaster'
import type { DamageReport } from '@/lib/types'

type Filter = 'pending' | 'verified' | 'rejected'

export default function QueuePage() {
  return <Suspense fallback={<div className="page wide"><Skeletons n={3} /></div>}><Queue /></Suspense>
}

function Queue() {
  const { t, num, user } = useApp()
  const event = useSearchParams().get('event')
  const [filter, setFilter] = useState<Filter>('pending')
  const { data, error, cachedAt, reload } = useData<{ reports: DamageReport[]; counts: Record<string, number>; can_verify: boolean }>(
    `/damage-reports?status=${filter}${event && /^\d+$/.test(event) ? `&event=${event}` : ''}`,
  )
  const c = data?.counts ?? {}

  return (
    <div className="page wide">
      <Link href={event ? `/disaster/${event}` : '/disaster'} className="sub">‹ {t('দুর্যোগ সুরক্ষা', 'Disaster Shield')}</Link>
      <h1 className="large-title">{t('ক্ষতি যাচাই', 'Verify damage')}</h1>
      <p className="sub">{user?.district ? t(`${user.district} জেলার রিপোর্ট`, `Reports from ${user.district}`) : ' '}</p>
      <CachedBadge cachedAt={cachedAt} />

      <div style={{ maxWidth: 480, marginTop: 14 }}>
        <Segmented
          value={filter}
          onChange={setFilter}
          options={[
            { id: 'pending', label: `${t('অপেক্ষায়', 'Waiting')} (${num(c.pending ?? 0)})` },
            { id: 'verified', label: `${t('যাচাইকৃত', 'Verified')} (${num((c.approved ?? 0) + (c.adjusted ?? 0))})` },
            { id: 'rejected', label: `${t('বাতিল', 'Rejected')} (${num(c.rejected ?? 0)})` },
          ]}
        />
      </div>

      <div className="ds-events">
        {!data && !error && <Skeletons n={3} />}
        {error && !data && <div className="notice high" role="alert">{error}</div>}
        {data && data.reports.length === 0 && <Empty icon="✅">{filter === 'pending' ? t('যাচাইয়ের জন্য কোনো রিপোর্ট নেই।', 'Nothing waiting for a check.') : t('কিছু নেই।', 'Nothing here.')}</Empty>}
        {data?.reports.map((r) => <ReportCard key={r.id} report={r} onDone={reload} />)}
      </div>
    </div>
  )
}

function ReportCard({ report: r, onDone }: { report: DamageReport; onDone: () => void }) {
  const { t, num, pick, lang, toast } = useApp()
  const [mode, setMode] = useState<'adjust' | 'reject' | null>(null)
  const [pct, setPct] = useState(r.loss_pct)
  const [note, setNote] = useState('')
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')
  const [media, setMedia] = useState(false)
  const adjustedBdt = r.expected_kg * r.price_per_kg * (pct / 100)

  const verify = async (action: 'approve' | 'adjust' | 'reject') => {
    setBusy(true)
    setError('')
    try {
      await api(`/damage-reports/${r.id}/verify`, { body: { action, loss_pct: action === 'adjust' ? pct : undefined, note: note.trim() || undefined } })
      toast(action === 'approve' ? t('অনুমোদন করা হয়েছে', 'Approved') : action === 'adjust' ? t('সংশোধন করে অনুমোদন', 'Approved with changes') : t('বাতিল করা হয়েছে', 'Rejected'))
      onDone()
    } catch (e) {
      setError((e as Error).message)
    } finally {
      setBusy(false)
    }
  }

  return (
    <article className="ds-report">
      <div className="row" style={{ alignItems: 'flex-start' }}>
        <span className="thumb" aria-hidden>{DAMAGE_EMOJI[r.damage_type] ?? '❓'}</span>
        <div className="grow" style={{ minWidth: 0 }}>
          <b>{r.farmer?.name ?? '—'}</b>
          {r.farmer?.phone && <a href={`tel:${r.farmer.phone}`} className="sub small" style={{ marginLeft: 8 }}>📞 {r.farmer.phone}</a>}
          <div className="ds-meta">
            <span>{r.field?.name}{r.field?.village ? ` · ${r.field.village}` : ''}</span>
            <span>{[r.upazila, r.district].filter(Boolean).join(', ')}</span>
            <span>{dateLabel(r.created_at, lang)}</span>
            {r.on_behalf && r.submitted_by && <span className="ds-tag">{t(`এজেন্ট ${r.submitted_by} পাঠিয়েছেন`, `Sent by agent ${r.submitted_by}`)}</span>}
          </div>
          {r.event && <div className="sub small">{r.event.name}</div>}
        </div>
        <StatusFlag status={r.status} />
      </div>

      <div className="row" style={{ gap: 8, flexWrap: 'wrap' }}>
        <span className="ds-tag">{pick(r.crop_label)}</span>
        <span className="ds-tag">{pick(r.damage_label)}</span>
        <span className="ds-tag">{num(Math.round(r.area_acres * 100) / 100)} {t('একর', 'acres')}</span>
      </div>

      <div className="ds-loss">
        <span>{t('কৃষকের দাবি', 'Farmer says')}<b>{num(r.loss_pct)}%</b></span>
        <span>{t('আনুমানিক ক্ষতি', 'Estimated loss')}<b>{kg(r.loss_kg, num, t)}</b></span>
        <span>{t('মূল্য', 'Value')}<b>{taka(r.loss_bdt, num, t)}</b></span>
      </div>
      <p className="sub small">{t(`হিসাব: প্রত্যাশিত ফলন ${kg(r.expected_kg, num, t)} × ${num(r.loss_pct)}% × ৳${num(r.price_per_kg)}/কেজি (${r.price_source})`, `Basis: expected yield ${kg(r.expected_kg, num, t)} × ${r.loss_pct}% × ৳${r.price_per_kg}/kg (${r.price_source})`)}</p>
      {r.note && <p className="notice info">“{r.note}”</p>}

      {(r.photos > 0 || r.has_voice) && (
        media ? <Media report={r} /> : (
          <button type="button" className="btn soft small" onClick={() => setMedia(true)}>
            🔒 {t(`${num(r.photos)}টি ছবি${r.has_voice ? ' ও কথা' : ''} দেখুন`, `See ${r.photos} photo(s)${r.has_voice ? ' and voice' : ''}`)}
          </button>
        )
      )}

      {r.status !== 'pending' && (
        <p className="sub small">
          {r.reviewer && `${r.reviewer} · `}{r.verified_loss_pct !== null && t(`যাচাইকৃত ${num(r.verified_loss_pct)}% · ${taka(r.verified_loss_bdt ?? 0, num, t)}`, `Verified ${r.verified_loss_pct}% · ${taka(r.verified_loss_bdt ?? 0, num, t)}`)}
          {r.review_note && ` · “${r.review_note}”`}
        </p>
      )}

      {r.can_verify && (
        <div className="ds-verify">
          {mode === 'adjust' && (
            <div className="ds-pct">
              <label htmlFor={`pct-${r.id}`}>{t('মাঠে দেখা ক্ষতি', 'Loss seen in the field')}</label>
              <output htmlFor={`pct-${r.id}`}>{num(pct)}%</output>
              <input id={`pct-${r.id}`} type="range" min={0} max={100} step={5} value={pct} onChange={(e) => setPct(Number(e.target.value))} />
              <span className="sub small" style={{ textAlign: 'center' }}>≈ {taka(adjustedBdt, num, t)}</span>
            </div>
          )}
          {mode && (
            <textarea className="input" rows={2} maxLength={1000} value={note} onChange={(e) => setNote(e.target.value)}
              placeholder={mode === 'reject' ? t('কেন বাতিল? (আবশ্যক)', 'Why rejected? (required)') : t('কী দেখেছেন? (আবশ্যক)', 'What did you see? (required)')} aria-label={t('নোট', 'Note')} />
          )}
          {error && <div className="notice high" role="alert">{error}</div>}
          <div className="ds-actions">
            {!mode && (
              <>
                <button className="btn" disabled={busy} onClick={() => verify('approve')}>✓ {t('অনুমোদন', 'Approve')}</button>
                <button className="btn soft" disabled={busy} onClick={() => setMode('adjust')}>✎ {t('% বদলান', 'Adjust %')}</button>
                <button className="btn danger" disabled={busy} onClick={() => setMode('reject')}>✕ {t('বাতিল', 'Reject')}</button>
              </>
            )}
            {mode && (
              <>
                <button className="btn soft" disabled={busy} onClick={() => { setMode(null); setError(''); setPct(r.loss_pct) }}>{t('পেছনে', 'Back')}</button>
                <button className={`btn${mode === 'reject' ? ' danger' : ''}`} disabled={busy || !note.trim()} onClick={() => verify(mode)}>
                  {busy ? t('অপেক্ষা করুন…', 'Please wait…') : mode === 'reject' ? t('বাতিল নিশ্চিত করুন', 'Confirm reject') : t('সংশোধন করে অনুমোদন', 'Approve with changes')}
                </button>
              </>
            )}
          </div>
        </div>
      )}
    </article>
  )
}

/** Private photos and voice, fetched with the login token; nothing has a public URL. */
function Media({ report: r }: { report: DamageReport }) {
  const { t, num } = useApp()
  const [urls, setUrls] = useState<{ photos: string[]; voice: string | null } | null>(null)
  const [error, setError] = useState('')

  useEffect(() => {
    let alive = true
    const made: string[] = []
    const url = (b: Blob) => { const u = URL.createObjectURL(b); made.push(u); return u }
    Promise.all([
      Promise.all(Array.from({ length: r.photos }, (_, i) => fetchBlob(`/damage-reports/${r.id}/photos/${i}`).then(url))),
      r.has_voice ? fetchBlob(`/damage-reports/${r.id}/voice`).then(url) : Promise.resolve(null),
    ])
      .then(([photos, voice]) => { if (alive) setUrls({ photos, voice }) })
      .catch((e) => { if (alive) setError((e as Error).message) })
    return () => { alive = false; made.forEach((u) => URL.revokeObjectURL(u)) }
  }, [r.id, r.photos, r.has_voice])

  if (error) return <div className="notice warn" role="alert">{error}</div>
  if (!urls) return <Skeletons n={1} />
  return (
    <div className="stack" style={{ gap: 8 }}>
      <div className="ds-photos">
        {urls.photos.map((u, i) => (
          <a key={u} href={u} target="_blank" rel="noreferrer">
            {/* eslint-disable-next-line @next/next/no-img-element -- private blob, not optimisable */}
            <img src={u} alt={t(`ক্ষতির ছবি ${num(i + 1)}`, `Damage photo ${i + 1}`)} />
          </a>
        ))}
      </div>
      {urls.voice && <audio src={urls.voice} controls style={{ width: '100%' }} />}
    </div>
  )
}
