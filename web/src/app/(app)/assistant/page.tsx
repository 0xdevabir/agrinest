'use client'

import { useEffect, useMemo, useRef, useState, type FormEvent } from 'react'
import { ListenButton } from '@/components/ListenButton'
import { CachedBadge } from '@/components/network'
import { Empty, Skeletons, dateLabel } from '@/components/ui'
import { api } from '@/lib/api'
import { useApp, useData } from '@/lib/app'
import { useOnline } from '@/lib/network'
import type { AssistantMessage } from '@/lib/types'

/** Questions a farmer can tap instead of typing or speaking. */
const QUICK = [
  { bn: 'ধানের পাতা হলুদ হয়ে যাচ্ছে কেন?', en: 'Why are my rice leaves turning yellow?' },
  { bn: 'এই সপ্তাহে কি সেচ দেব?', en: 'Should I irrigate this week?' },
  { bn: 'ধানে ব্লাস্ট রোগ হলে কী করব?', en: 'What do I do about rice blast?' },
  { bn: 'বৃষ্টির পরে জমিতে কী করব?', en: 'What should I do in the field after heavy rain?' },
  { bn: 'ধান কখন কাটব, কীভাবে শুকাব?', en: 'When should I harvest and how do I dry the paddy?' },
  { bn: 'এখন ধান বিক্রি করব নাকি রাখব?', en: 'Should I sell my paddy now or store it?' },
]

const CONFIDENCE = {
  high: { bn: 'নিশ্চিত', en: 'Confident', bg: 'rgba(79, 163, 91, .16)', fg: '#2e6b38' },
  medium: { bn: 'মোটামুটি নিশ্চিত', en: 'Fairly sure', bg: 'rgba(217, 162, 27, .18)', fg: '#7a5600' },
  low: { bn: 'নিশ্চিত নই', en: 'Not sure', bg: 'rgba(217, 68, 63, .13)', fg: '#ad2a25' },
} as const

// The Web Speech API is not in the TypeScript DOM library yet.
type Recognition = {
  lang: string
  interimResults: boolean
  maxAlternatives: number
  onresult: ((e: { results: ArrayLike<ArrayLike<{ transcript: string }> & { isFinal: boolean }> }) => void) | null
  onerror: ((e: { error: string }) => void) | null
  onend: (() => void) | null
  start: () => void
  stop: () => void
}

/**
 * Only browsers whose speech service actually knows Bangla: Chrome (desktop/Android) and Edge.
 * Safari, iOS browsers (all WebKit) and Brave expose the API but return phonetic junk for bn-BD,
 * or fail with a network error, so the mic is hidden there and the farmer types instead.
 */
function recognitionClass(): (new () => Recognition) | null {
  if (typeof window === 'undefined') return null
  const w = window as unknown as { SpeechRecognition?: new () => Recognition; webkitSpeechRecognition?: new () => Recognition }
  const Rec = w.SpeechRecognition ?? w.webkitSpeechRecognition ?? null
  if (!Rec) return null
  const ua = navigator.userAgent
  const ios = /iPhone|iPad|iPod/.test(ua) || (/Macintosh/.test(ua) && navigator.maxTouchPoints > 1)
  const chromium = /Chrome\/|Edg\//.test(ua) && !ios
  const brave = !!(navigator as unknown as { brave?: unknown }).brave
  return chromium && !brave ? Rec : null
}

/** A usable transcript has real words: Bangla letters for bn, letters for en. Junk like "-l--ra--e--" is rejected. */
function looksLikeSpeech(s: string, lang: string): boolean {
  const text = s.trim()
  if (text.length < 2) return false
  const letters = (text.match(lang === 'en' ? /[A-Za-zঀ-৿]/g : /[ঀ-৿]/g) ?? []).length
  const visible = text.replace(/\s/g, '').length
  return letters >= 2 && letters / visible >= 0.6
}

export default function AssistantPage() {
  const { t, lang, toast } = useApp()
  const online = useOnline()
  const { data, error, cachedAt, reload } = useData<{ messages: AssistantMessage[] }>('/assistant/history')
  const [local, setLocal] = useState<Record<number, AssistantMessage>>({})
  const [text, setText] = useState('')
  const [asking, setAsking] = useState<string | null>(null)
  const [listening, setListening] = useState(false)
  const [canListen, setCanListen] = useState(false)
  const recognition = useRef<Recognition | null>(null)
  const bottom = useRef<HTMLDivElement>(null)

  useEffect(() => setCanListen(!!recognitionClass()), [])
  useEffect(() => () => recognition.current?.stop(), [])

  // History from the server, with answers from this visit (and escalations) laid over it.
  const messages = useMemo(() => {
    const byId = new Map<number, AssistantMessage>()
    for (const m of data?.messages ?? []) byId.set(m.id, m)
    for (const m of Object.values(local)) byId.set(m.id, m)
    return [...byId.values()].sort((a, b) => a.id - b.id)
  }, [data, local])

  useEffect(() => { bottom.current?.scrollIntoView({ behavior: 'smooth', block: 'end' }) }, [messages.length, asking])

  const ask = async (question: string) => {
    const q = question.trim()
    if (!q || asking) return
    if (!online) { toast(t('ইন্টারনেট নেই। সংযোগ পেলে আবার প্রশ্ন করুন।', 'You are offline. Ask again when connected.')); return }
    setAsking(q)
    setText('')
    try {
      // The server waits up to ~40 s for the AI before falling back to a saved answer.
      const res = await api<{ message: AssistantMessage }>('/assistant/ask', { body: { question: q, lang }, timeoutMs: 50_000 })
      setLocal((m) => ({ ...m, [res.message.id]: res.message }))
    } catch (e) {
      setText(q)
      toast((e as Error).message)
    } finally {
      setAsking(null)
    }
  }

  const escalate = async (m: AssistantMessage) => {
    try {
      const res = await api<{ message: AssistantMessage; notice: string }>(`/assistant/${m.id}/escalate`, { method: 'POST' })
      setLocal((all) => ({ ...all, [res.message.id]: res.message }))
      toast(res.notice)
    } catch (e) {
      toast((e as Error).message)
    }
  }

  const listen = () => {
    if (listening) { recognition.current?.stop(); return }
    const Rec = recognitionClass()
    if (!Rec) return
    const rec = new Rec()
    rec.lang = lang === 'en' ? 'en-IN' : 'bn-BD'
    rec.interimResults = true
    rec.maxAlternatives = 1
    let heard = ''
    rec.onresult = (e) => {
      heard = Array.from(e.results).map((r) => r[0].transcript).join(' ')
      setText(heard)
    }
    rec.onerror = (e) => {
      if (e.error === 'not-allowed' || e.error === 'service-not-allowed') toast(t('মাইক্রোফোনের অনুমতি দিন, অথবা লিখে প্রশ্ন করুন।', 'Allow the microphone, or type your question.'))
      else if (e.error === 'no-speech') toast(t('কিছু শোনা যায়নি। আবার বলুন।', 'Nothing heard. Try again.'))
      else if (e.error === 'network') toast(t('কথা চেনার জন্য ইন্টারনেট লাগে। লিখে প্রশ্ন করুন।', 'Voice needs the internet. Please type.'))
    }
    rec.onend = () => {
      setListening(false)
      recognition.current = null
      if (!heard.trim()) return
      if (looksLikeSpeech(heard, lang)) { ask(heard); return }
      setText('')
      toast(t('কথাটা ঠিক বোঝা যায়নি। আবার বলুন, অথবা লিখে প্রশ্ন করুন।', 'Could not understand that. Try again, or type your question.'))
    }
    recognition.current = rec
    setListening(true)
    try { rec.start() } catch { setListening(false) }
  }

  const submit = (e: FormEvent) => { e.preventDefault(); ask(text) }

  return (
    <div className="page">
      <h1 className="large-title">{t('কৃষি বন্ধু', 'Krishi Bondhu')}</h1>
      <p className="sub">{t('আপনার জমি অনুযায়ী উত্তর, BRRI · DAE · BARI · BAMIS এর তথ্য থেকে', 'Answers for your own field, from BRRI · DAE · BARI · BAMIS')}</p>

      {!online && (
        <div className="notice warn" role="status" style={{ marginTop: 12 }}>
          <span aria-hidden>📴</span>
          <span>{t('ইন্টারনেট নেই। আগের উত্তরগুলো দেখতে পারেন। জরুরি হলে কৃষি কল সেন্টারে ফোন করুন: ১৬১২৩', 'You are offline. Earlier answers are below. If urgent, call the Krishi Call Centre: 16123')}</span>
        </div>
      )}
      {cachedAt && <div style={{ marginTop: 10 }}><CachedBadge cachedAt={cachedAt} /></div>}
      {error && !data && <div className="notice high" role="alert" style={{ marginTop: 12 }}>{error}<button className="btn small soft" onClick={reload}>{t('আবার চেষ্টা', 'Retry')}</button></div>}

      <section aria-label={t('কথোপকথন', 'Conversation')} aria-live="polite" className="stack" style={{ marginTop: 16 }}>
        {!data && !error && <Skeletons n={2} />}
        {data && !messages.length && !asking && (
          <Empty icon="🌾">{t('আপনার ফসল, রোগ-পোকা, আবহাওয়া বা দাম নিয়ে প্রশ্ন করুন। মাইকে চাপ দিয়ে বাংলায় বলুন।', 'Ask about your crop, pests, weather or prices. Tap the mic and speak.')}</Empty>
        )}
        {messages.map((m) => <Exchange key={m.id} m={m} onEscalate={() => escalate(m)} online={online} />)}
        {asking && (
          <>
            <Bubble>{asking}</Bubble>
            <div className="card" role="status" style={{ display: 'flex', gap: 10, alignItems: 'center' }}>
              <span aria-hidden>🌱</span><span className="sub">{t('কৃষি বন্ধু ভাবছে…', 'Krishi Bondhu is thinking…')}</span>
            </div>
          </>
        )}
        <div ref={bottom} />
      </section>

      <div style={{ position: 'sticky', bottom: 'calc(env(safe-area-inset-bottom) + 84px)', marginTop: 16, paddingTop: 8, background: 'var(--paper)' }}>
        <div className="chips" role="list" aria-label={t('তৈরি প্রশ্ন', 'Quick questions')} style={{ marginBottom: 10 }}>
          {QUICK.map((q) => (
            <button key={q.bn} role="listitem" className="chip" disabled={!!asking || !online} onClick={() => ask(t(q.bn, q.en))}>{t(q.bn, q.en)}</button>
          ))}
        </div>
        <form onSubmit={submit} className="row" style={{ alignItems: 'stretch' }}>
          {canListen && (
            <button
              type="button"
              className="btn"
              onClick={listen}
              disabled={!!asking || !online}
              aria-pressed={listening}
              aria-label={listening ? t('শোনা বন্ধ করুন', 'Stop listening') : t('মাইকে বলে প্রশ্ন করুন', 'Ask by voice')}
              style={{ minWidth: 64, minHeight: 64, borderRadius: 32, padding: 0, fontSize: 26, background: listening ? 'var(--urgent, #d9443f)' : undefined }}
            >
              <span aria-hidden>{listening ? '⏹' : '🎙️'}</span>
            </button>
          )}
          <label htmlFor="kb-q" className="sr-only" style={{ position: 'absolute', width: 1, height: 1, overflow: 'hidden', clip: 'rect(0 0 0 0)' }}>{t('আপনার প্রশ্ন', 'Your question')}</label>
          <input
            id="kb-q"
            className="input"
            value={text}
            maxLength={500}
            onChange={(e) => setText(e.target.value)}
            placeholder={listening ? t('শুনছি… বলুন', 'Listening… speak now') : t('প্রশ্ন লিখুন বা মাইকে বলুন', 'Type or speak your question')}
            style={{ minHeight: 64, flex: 1 }}
            disabled={!!asking}
          />
          <button type="submit" className="btn" disabled={!text.trim() || !!asking || !online} style={{ minHeight: 64 }}>{t('পাঠান', 'Send')}</button>
        </form>
        {!canListen && <p className="sub small" style={{ marginTop: 6 }}>{t('এই ফোনে কথা বলে প্রশ্ন করা যায় না। লিখে প্রশ্ন করুন।', 'Voice input is not available on this phone. Please type.')}</p>}
      </div>
    </div>
  )
}

function Bubble({ children }: { children: string }) {
  return (
    <div style={{ alignSelf: 'flex-end', maxWidth: '85%', background: 'var(--sage)', color: 'var(--on-sage)', padding: '10px 14px', borderRadius: '18px 18px 4px 18px', fontWeight: 500 }}>
      {children}
    </div>
  )
}

function Exchange({ m, onEscalate, online }: { m: AssistantMessage; onEscalate: () => void; online: boolean }) {
  const { t, pick, lang } = useApp()
  const [sending, setSending] = useState(false)
  const answer = lang === 'en' && m.answer_en ? m.answer_en : m.answer_bn
  const conf = CONFIDENCE[m.confidence]
  const q = m.officer_question

  return (
    <>
      <Bubble>{m.question}</Bubble>
      <article className="card stack" style={{ gap: 10, borderRadius: '18px 18px 18px 4px' }} aria-label={t('কৃষি বন্ধুর উত্তর', 'Krishi Bondhu answer')}>
        <div className="row" style={{ flexWrap: 'wrap', gap: 6 }}>
          {m.cached && m.cached_label && <span className="pill cached-badge" role="status"><span aria-hidden>🕘</span>{pick(m.cached_label)}</span>}
          {m.mode !== 'off_topic' && <span className="pill" style={{ background: conf.bg, color: conf.fg }}>{t(conf.bn, conf.en)}</span>}
          {m.safety_flags.includes('dose_request') && <span className="pill" style={{ background: 'rgba(217, 68, 63, .13)', color: '#ad2a25' }}>{t('মাত্রা বলা হয় না', 'No doses given')}</span>}
          <span className="sub small" style={{ marginLeft: 'auto' }}>{dateLabel(m.created_at, lang)}</span>
        </div>

        <p style={{ whiteSpace: 'pre-line', lineHeight: 1.6, fontSize: 17 }}>{answer}</p>

        {m.context.length > 0 && (
          <div className="row" style={{ flexWrap: 'wrap', gap: 6 }} aria-label={t('যে তথ্য দেখে উত্তর', 'Personalised with')}>
            {m.context.map((c) => <span key={c.en} className="pill" style={{ background: 'var(--tint)', color: 'var(--sage)' }}>{pick(c)}</span>)}
          </div>
        )}

        {m.citations.length > 0 && (
          <div className="small">
            <div className="sub small" style={{ fontWeight: 600, marginBottom: 2 }}>{t('সূত্র', 'Sources')}</div>
            <ul style={{ margin: 0, paddingLeft: 18 }}>
              {m.citations.map((c) => (
                <li key={c.id}>
                  {c.url ? <a href={c.url} target="_blank" rel="noopener noreferrer">{t(c.title, c.title_en)}</a> : t(c.title, c.title_en)}
                  <span className="sub small"> · {c.source}</span>
                </li>
              ))}
            </ul>
          </div>
        )}

        <div className="row" style={{ flexWrap: 'wrap' }}>
          <ListenButton text={answer} lang={lang === 'en' && m.answer_en ? 'en' : 'bn'} />
          {!q && m.mode !== 'off_topic' && (
            <button
              className={`btn small${m.needs_officer ? '' : ' soft'}`}
              disabled={sending || !online}
              onClick={async () => { setSending(true); await onEscalate(); setSending(false) }}
            >
              <span aria-hidden>👨‍🌾</span>{t('অফিসারকে জিজ্ঞাসা করুন', 'Ask the officer')}
            </button>
          )}
        </div>

        {q && (
          <div className={`notice ${q.status === 'answered' ? 'info' : 'warn'}`} role="status" style={{ flexDirection: 'column', gap: 4 }}>
            {q.status === 'open'
              ? <span>⏳ {t('অফিসারের কাছে পাঠানো হয়েছে। উত্তর এলে SMS ও অ্যাপে জানানো হবে।', 'Sent to the officer. You will get an SMS and an in-app alert when they answer.')}</span>
              : (
                <>
                  <b>✅ {t('অফিসারের উত্তর', 'Officer’s answer')}{q.officer ? ` · ${q.officer}` : ''}</b>
                  <span style={{ whiteSpace: 'pre-line' }}>{q.answer}</span>
                  {q.answer && <ListenButton text={q.answer} lang="bn" />}
                </>
              )}
          </div>
        )}
      </article>
    </>
  )
}
