'use client'

import { useState } from 'react'
import { CachedBadge } from '@/components/network'
import { Empty, Segmented, Skeletons, dateLabel } from '@/components/ui'
import { api } from '@/lib/api'
import { useApp, useData } from '@/lib/app'
import type { OfficerQuestion } from '@/lib/types'

/** Questions farmers sent from Krishi Bondhu to this officer's district. */
export default function OfficerQuestionsPage() {
  const { t, num, user } = useApp()
  const [status, setStatus] = useState<'open' | 'answered'>('open')
  const { data, error, cachedAt, reload } = useData<{ questions: OfficerQuestion[]; open: number }>(`/officer/questions?status=${status}`)

  if (user && user.role !== 'officer') {
    return <div className="page"><div className="notice high" role="alert">{t('শুধু কৃষি অফিসার এই পাতা দেখতে পারেন।', 'Only agriculture officers can see this page.')}</div></div>
  }

  return (
    <div className="page">
      <h1 className="large-title">{t('কৃষকের প্রশ্ন', 'Farmer questions')}</h1>
      <p className="sub">
        {user?.district ? t(`${user.district} জেলা · কৃষি বন্ধু থেকে পাঠানো`, `${user.district} district · sent from Krishi Bondhu`) : ' '}
        {data ? ` · ${t(`${num(data.open)}টি উত্তরের অপেক্ষায়`, `${num(data.open)} waiting`)}` : ''}
      </p>

      <div style={{ maxWidth: 360, margin: '16px 0' }}>
        <Segmented value={status} onChange={setStatus} options={[{ id: 'open', label: t('অপেক্ষায়', 'Waiting') }, { id: 'answered', label: t('উত্তর দেওয়া', 'Answered') }]} />
      </div>
      {cachedAt && <div style={{ marginBottom: 12 }}><CachedBadge cachedAt={cachedAt} /></div>}
      {error && !data && <div className="notice high" role="alert">{error}</div>}

      <div className="stack">
        {!data && !error && <Skeletons n={3} />}
        {data && !data.questions.length && <Empty icon="✅">{status === 'open' ? t('কোনো প্রশ্ন অপেক্ষায় নেই', 'No questions waiting') : t('এখনো কোনো উত্তর দেওয়া হয়নি', 'No answers yet')}</Empty>}
        {data?.questions.map((q) => <QuestionCard key={q.id} q={q} onAnswered={reload} />)}
      </div>
    </div>
  )
}

function QuestionCard({ q, onAnswered }: { q: OfficerQuestion; onAnswered: () => void }) {
  const { t, pick, lang, toast } = useApp()
  const [answer, setAnswer] = useState('')
  const [busy, setBusy] = useState(false)
  const id = `oq-${q.id}`

  const send = async () => {
    if (answer.trim().length < 2) return
    setBusy(true)
    try {
      const res = await api<{ notice: string }>(`/officer/questions/${q.id}/answer`, { body: { answer: answer.trim() } })
      toast(res.notice)
      setAnswer('')
      onAnswered()
    } catch (e) {
      toast((e as Error).message)
    } finally {
      setBusy(false)
    }
  }

  return (
    <article className="card stack" style={{ gap: 10 }} aria-labelledby={`${id}-q`}>
      <div className="row" style={{ flexWrap: 'wrap', gap: 6 }}>
        <b>{q.farmer?.name ?? t('কৃষক', 'Farmer')}</b>
        {q.farmer?.upazila && <span className="sub small">{q.farmer.upazila}</span>}
        {q.field && <span className="pill" style={{ background: 'var(--tint)', color: 'var(--sage)' }}>{q.field.name}</span>}
        <span className="sub small" style={{ marginLeft: 'auto' }}>{dateLabel(q.created_at, lang)}</span>
      </div>

      <p id={`${id}-q`} style={{ fontSize: 17, fontWeight: 600 }}>“{q.question}”</p>

      {q.context.length > 0 && (
        <div className="row" style={{ flexWrap: 'wrap', gap: 6 }}>
          {q.context.map((c) => <span key={c.en} className="pill" style={{ background: 'var(--tint)', color: 'var(--sage)' }}>{pick(c)}</span>)}
        </div>
      )}

      {q.ai_answer && (
        <details>
          <summary className="sub small" style={{ cursor: 'pointer' }}>{t('কৃষি বন্ধু যা বলেছিল', 'What Krishi Bondhu said')}{q.confidence ? ` · ${q.confidence}` : ''}</summary>
          <p className="small" style={{ whiteSpace: 'pre-line', marginTop: 6 }}>{q.ai_answer}</p>
          {q.citations.length > 0 && <p className="sub small" style={{ marginTop: 4 }}>{t('সূত্র', 'Sources')}: {q.citations.map((c) => c.source).filter((s, i, all) => all.indexOf(s) === i).join(', ')}</p>}
        </details>
      )}

      {q.status === 'answered' ? (
        <div className="notice info" style={{ flexDirection: 'column', gap: 4 }}>
          <b>{t('আপনার উত্তর', 'Answer')}{q.officer ? ` · ${q.officer}` : ''}</b>
          <span style={{ whiteSpace: 'pre-line' }}>{q.answer}</span>
        </div>
      ) : (
        <>
          <label htmlFor={`${id}-a`} className="sub small">{t('উত্তর লিখুন (কৃষক SMS ও অ্যাপে পাবেন)', 'Write the answer (the farmer gets an SMS and an in-app alert)')}</label>
          <textarea id={`${id}-a`} className="input" rows={3} maxLength={2000} value={answer} onChange={(e) => setAnswer(e.target.value)} />
          <p className="sub small">{t('রাসায়নিকের নাম বা মাত্রা দিলে BRRI/DAE এর সুপারিশ অনুযায়ী দিন।', 'If you name a chemical or dose, follow BRRI/DAE recommendations.')}</p>
          <button className="btn" disabled={busy || answer.trim().length < 2} onClick={send}>{busy ? t('পাঠানো হচ্ছে…', 'Sending…') : t('উত্তর পাঠান', 'Send answer')}</button>
        </>
      )}
    </article>
  )
}
