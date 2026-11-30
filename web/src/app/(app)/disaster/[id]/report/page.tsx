'use client'

import Link from 'next/link'
import { useParams, useSearchParams } from 'next/navigation'
import { Suspense, useEffect, useRef, useState } from 'react'
import { DAMAGE_EMOJI, EVENT_EMOJI } from '@/components/disaster'
import { FlowDone, Skeletons, kg } from '@/components/ui'
import { ApiError, upload, uuid } from '@/lib/api'
import { useApp, useData } from '@/lib/app'
import { PhotoError, compressPhoto } from '@/lib/compress'
import { taka } from '@/lib/disaster'
import type { Crop, DamageReport, DamageType, DisasterEvent, DisasterMeta } from '@/lib/types'

const MAX_PHOTOS = 4
const MAX_VOICE_MS = 60_000

type Photo = { id: string; blob: Blob; url: string }

export default function ReportPage() {
  return <Suspense fallback={<div className="page"><Skeletons n={3} /></div>}><ReportForm /></Suspense>
}

function ReportForm() {
  const { id } = useParams<{ id: string }>()
  const search = useSearchParams()
  const { t, num, pick } = useApp()
  const { data, error: loadError } = useData<DisasterMeta & { event: DisasterEvent }>(`/disasters/${id}`)
  const event = data?.event
  const open = event?.my_fields.filter((f) => !f.report_id) ?? []

  const [fieldId, setFieldId] = useState<number | null>(null)
  const [damage, setDamage] = useState<DamageType | null>(null)
  const [pct, setPct] = useState(50)
  const [more, setMore] = useState(false)
  const [note, setNote] = useState('')
  const [crop, setCrop] = useState<string | null>(null)
  const [needCrop, setNeedCrop] = useState(false)
  const [photos, setPhotos] = useState<Photo[]>([])
  const [preparing, setPreparing] = useState(0)
  const [photoError, setPhotoError] = useState('')
  const [voice, setVoice] = useState<Blob | null>(null)
  const [sending, setSending] = useState(false)
  const [progress, setProgress] = useState(0)
  const [error, setError] = useState('')
  const [done, setDone] = useState<DamageReport | null>(null)
  const camera = useRef<HTMLInputElement>(null)
  const key = useRef(uuid())

  // The field comes from the link (?field=) or is the only one left to report.
  useEffect(() => {
    if (fieldId !== null || !event) return
    const left = event.my_fields.filter((f) => !f.report_id)
    const wanted = Number(search.get('field'))
    const choice = left.find((f) => f.id === wanted) ?? (left.length === 1 ? left[0] : null)
    if (choice) setFieldId(choice.id)
  }, [event, fieldId, search])

  // A different answer is a different attempt; a retry of the same one reuses the key.
  useEffect(() => { key.current = uuid() }, [fieldId, damage, pct, note, crop, photos, voice])
  // Preview URLs are freed when a photo is removed, and all of them when the page is left.
  const shown = useRef<Photo[]>([])
  shown.current = photos
  useEffect(() => () => shown.current.forEach((p) => URL.revokeObjectURL(p.url)), [])
  const removePhoto = (p: Photo) => {
    URL.revokeObjectURL(p.url)
    setPhotos((ps) => ps.filter((x) => x.id !== p.id))
  }

  const { data: catalog } = useData<{ crops: Crop[] }>(needCrop ? '/catalog' : null)

  if (!data) return <div className="page">{loadError ? <div className="notice high" role="alert">{loadError}</div> : <Skeletons n={3} />}</div>
  if (!event) return null

  const field = event.my_fields.find((f) => f.id === fieldId) ?? null
  const types = data.damage_types

  const chooseDamage = (d: DamageType) => {
    setDamage(d)
    setPct(types[d]?.default_pct ?? 50)
  }

  const addPhotos = async (files: File[]) => {
    setPhotoError('')
    const take = files.slice(0, Math.max(0, MAX_PHOTOS - photos.length - preparing))
    for (const f of take) {
      setPreparing((n) => n + 1)
      try {
        const blob = await compressPhoto(f)
        setPhotos((ps) => [...ps, { id: uuid(), blob, url: URL.createObjectURL(blob) }])
      } catch (e) {
        setPhotoError(e instanceof PhotoError ? e.message : t('ছবিটি নেওয়া গেল না', 'Could not use this photo'))
      } finally {
        setPreparing((n) => n - 1)
      }
    }
  }

  const send = async () => {
    if (!field || !damage) return
    setSending(true)
    setError('')
    setProgress(0)
    const form = new FormData()
    form.append('field_id', String(field.id))
    form.append('damage_type', damage)
    form.append('loss_pct', String(pct))
    if (note.trim()) form.append('note', note.trim())
    if (crop) form.append('crop', crop)
    photos.forEach((p, i) => form.append('photos[]', p.blob, `photo-${i + 1}.jpg`))
    if (voice) form.append('voice', voice, `voice.${voice.type.includes('mp4') ? 'm4a' : voice.type.includes('ogg') ? 'ogg' : 'webm'}`)
    try {
      const { data: res } = await upload<{ report: DamageReport }>(`/disasters/${event.id}/reports`, form, {
        idempotencyKey: key.current,
        onProgress: (sent, total) => setProgress(Math.round((sent / total) * 100)),
      })
      setDone(res.report)
    } catch (e) {
      const err = e as ApiError
      if (err.status === 422 && !crop) setNeedCrop(true)
      setError(err.message)
    } finally {
      setSending(false)
    }
  }

  if (done) {
    return (
      <div className="page">
        <FlowDone
          icon="✅"
          title={t('রিপোর্ট পাঠানো হয়েছে', 'Report sent')}
          body={t(
            `আনুমানিক ক্ষতি ${kg(done.loss_kg, num, t)} (${taka(done.loss_bdt, num, t)})। উপজেলা কৃষি কর্মকর্তা যাচাই করবেন; ফলাফল অ্যাপে জানানো হবে।`,
            `Estimated loss ${kg(done.loss_kg, num, t)} (${taka(done.loss_bdt, num, t)}). The agriculture officer will check it; you will see the result in the app.`,
          )}
        >
          <Link href="/" className="btn block">{t('হোমে ফিরুন', 'Back to home')}</Link>
          {open.length > 1 && <Link href={`/disaster/${event.id}`} className="btn soft block">{t('আরেকটি জমির রিপোর্ট', 'Report another land')}</Link>}
        </FlowDone>
      </div>
    )
  }

  return (
    <div className="page">
      <Link href={`/disaster/${event.id}`} className="sub">‹ {event.name}</Link>
      <h1 className="large-title" style={{ fontSize: 28, marginTop: 6 }}>{EVENT_EMOJI[event.type]} {t('ক্ষতির রিপোর্ট', 'Damage report')}</h1>
      <p className="sub">{t('জমি বাছুন, ক্ষতির ছবিতে চাপুন, পাঠান।', 'Pick the land, tap the kind of damage, send.')}</p>

      {!event.accepts_reports && <div className="notice high" role="alert" style={{ marginTop: 12 }}>{t('এই দুর্যোগের রিপোর্ট নেওয়া বন্ধ।', 'Reports for this disaster are closed.')}</div>}
      {event.accepts_reports && event.my_fields.length === 0 && <div className="notice warn" style={{ marginTop: 12 }}>{t('দুর্যোগ এলাকায় আপনার কোনো জমি নেই।', 'You have no land in the disaster area.')}</div>}
      {event.accepts_reports && event.my_fields.length > 0 && open.length === 0 && <div className="notice info" style={{ marginTop: 12 }}>✓ {t('সব জমির রিপোর্ট পাঠানো হয়েছে।', 'All your land has been reported.')}</div>}

      {event.accepts_reports && open.length > 0 && (
        <div className="stack" style={{ gap: 18, marginTop: 14 }}>
          <section aria-labelledby="ds-step-field">
            <h2 id="ds-step-field" className="section-title" style={{ marginTop: 0 }}>১. {t('কোন জমি?', 'Which land?')}</h2>
            <div className="ds-fields" role="radiogroup">
              {event.my_fields.map((f) => (
                <button key={f.id} type="button" role="radio" aria-checked={fieldId === f.id} disabled={!!f.report_id} className={`ds-field${fieldId === f.id ? ' on' : ''}`} onClick={() => setFieldId(f.id)}>
                  <span className="ds-emoji" aria-hidden>{fieldId === f.id ? '✅' : '🌾'}</span>
                  <span className="grow"><b>{f.name}</b><span className="sub small" style={{ display: 'block' }}>{[f.farmer, f.village].filter(Boolean).join(' · ')}{f.report_id ? ` · ${t('রিপোর্ট পাঠানো হয়েছে', 'already reported')}` : ''}</span></span>
                </button>
              ))}
            </div>
          </section>

          {field && (
            <section aria-labelledby="ds-step-damage">
              <h2 id="ds-step-damage" className="section-title" style={{ marginTop: 0 }}>২. {t('কী ক্ষতি হয়েছে?', 'What happened to the crop?')}</h2>
              <div className="ds-choices" role="radiogroup">
                {(Object.keys(types) as DamageType[]).map((d) => (
                  <button key={d} type="button" role="radio" aria-checked={damage === d} className={`ds-choice${damage === d ? ' on' : ''}`} onClick={() => chooseDamage(d)}>
                    <span className="ds-emoji" aria-hidden>{DAMAGE_EMOJI[d] ?? '❓'}</span>
                    {pick(types[d])}
                  </button>
                ))}
              </div>
            </section>
          )}

          {field && damage && (
            <>
              <div className="ds-pct">
                <label htmlFor="ds-pct">{t('কত ভাগ ফসল নষ্ট?', 'How much of the crop is lost?')}</label>
                <output htmlFor="ds-pct">{num(pct)}%</output>
                <input id="ds-pct" type="range" min={0} max={100} step={5} value={pct} onChange={(e) => setPct(Number(e.target.value))} aria-valuetext={`${pct}%`} />
                <div className="row"><span>{t('সামান্য', 'A little')}</span><span>{t('অর্ধেক', 'Half')}</span><span>{t('সব', 'All')}</span></div>
              </div>

              {!more ? (
                <button type="button" className="btn soft block" onClick={() => setMore(true)}>📷 🎤 {t('ছবি বা কথা যোগ করুন (ঐচ্ছিক)', 'Add photos or a voice note (optional)')}</button>
              ) : (
                <div className="card ds-form">
                  <div className="ds-photos">
                    {photos.map((p, i) => (
                      <div key={p.id} className="ds-photo">
                        {/* eslint-disable-next-line @next/next/no-img-element -- local blob preview */}
                        <img src={p.url} alt={t(`ছবি ${num(i + 1)}`, `Photo ${i + 1}`)} />
                        <button type="button" aria-label={t(`ছবি ${num(i + 1)} সরান`, `Remove photo ${i + 1}`)} onClick={() => removePhoto(p)}>✕</button>
                      </div>
                    ))}
                    {Array.from({ length: preparing }, (_, i) => <span key={i} className="spinner" aria-label={t('ছবি ছোট করা হচ্ছে', 'Preparing photo')} />)}
                  </div>
                  {photoError && <div className="notice high" role="alert">{photoError}</div>}
                  <button type="button" className="btn soft block" disabled={photos.length + preparing >= MAX_PHOTOS} onClick={() => camera.current?.click()}>
                    📷 {t(`ক্ষতির ছবি তুলুন (${num(MAX_PHOTOS)}টি পর্যন্ত)`, `Take damage photos (up to ${MAX_PHOTOS})`)}
                  </button>
                  <input ref={camera} type="file" accept="image/*" capture="environment" multiple hidden onChange={(e) => { addPhotos(Array.from(e.target.files ?? [])); e.target.value = '' }} />
                  <VoiceNote value={voice} onChange={setVoice} />
                  <label>{t('লিখে বলুন (ঐচ্ছিক)', 'Write a note (optional)')}<textarea className="input" rows={2} maxLength={1000} value={note} onChange={(e) => setNote(e.target.value)} /></label>
                  <p className="sub small">🔒 {t('ছবি ও কথা গোপন থাকে; শুধু আপনি ও কৃষি কর্মকর্তা দেখতে পান। ছবির লোকেশন তথ্য মুছে ফেলা হয়।', 'Photos and voice stay private: only you and the agriculture officer can see them. Photo location data is removed.')}</p>
                </div>
              )}

              {needCrop && (
                <div className="card ds-form">
                  <b>{t('এই জমিতে কোন ফসল ছিল?', 'Which crop was on this land?')}</b>
                  <div className="chips" role="radiogroup">
                    {(catalog?.crops ?? []).map((c) => (
                      <button key={c.id} type="button" role="radio" aria-checked={crop === c.id} className={`chip${crop === c.id ? ' on' : ''}`} onClick={() => setCrop(c.id)}>{c.emoji} {pick(c)}</button>
                    ))}
                  </div>
                </div>
              )}

              {error && <div className="notice high" role="alert">{error}</div>}
              <button type="button" className="btn block" style={{ minHeight: 60, fontSize: 18 }} disabled={sending || preparing > 0 || (needCrop && !crop)} onClick={send}>
                {sending ? `${t('পাঠানো হচ্ছে…', 'Sending…')} ${progress ? `${num(progress)}%` : ''}` : `${t('রিপোর্ট পাঠান', 'Send report')} →`}
              </button>
              <p className="sub small">{t('রাসায়নিক বা সার বিষয়ে সিদ্ধান্তের আগে স্থানীয় কৃষি কর্মকর্তার (DAE) সাথে কথা বলুন।', 'Talk to your local agriculture officer (DAE) before any chemical or fertilizer decision.')}</p>
            </>
          )}
        </div>
      )}
    </div>
  )
}

/** Optional voice note, up to a minute. Hidden where the browser cannot record. */
function VoiceNote({ value, onChange }: { value: Blob | null; onChange: (b: Blob | null) => void }) {
  const { t, num } = useApp()
  const [recording, setRecording] = useState(false)
  const [seconds, setSeconds] = useState(0)
  const [error, setError] = useState('')
  const [url, setUrl] = useState<string | null>(null)
  const rec = useRef<MediaRecorder | null>(null)
  const supported = typeof window !== 'undefined' && typeof window.MediaRecorder !== 'undefined' && !!navigator.mediaDevices?.getUserMedia

  useEffect(() => {
    if (!value) { setUrl(null); return }
    const u = URL.createObjectURL(value)
    setUrl(u)
    return () => URL.revokeObjectURL(u)
  }, [value])

  useEffect(() => {
    if (!recording) return
    const started = Date.now()
    const tick = setInterval(() => {
      const ms = Date.now() - started
      setSeconds(Math.floor(ms / 1000))
      if (ms >= MAX_VOICE_MS) rec.current?.stop()
    }, 250)
    return () => clearInterval(tick)
  }, [recording])

  useEffect(() => () => rec.current?.stream.getTracks().forEach((tr) => tr.stop()), [])

  if (!supported) return null

  const start = async () => {
    setError('')
    try {
      const stream = await navigator.mediaDevices.getUserMedia({ audio: true })
      const type = ['audio/webm', 'audio/mp4', 'audio/ogg'].find((m) => MediaRecorder.isTypeSupported(m))
      const r = new MediaRecorder(stream, type ? { mimeType: type, audioBitsPerSecond: 32_000 } : undefined)
      const chunks: Blob[] = []
      r.ondataavailable = (e) => { if (e.data.size) chunks.push(e.data) }
      r.onstop = () => {
        stream.getTracks().forEach((tr) => tr.stop())
        setRecording(false)
        const blob = new Blob(chunks, { type: (r.mimeType || type || 'audio/webm').split(';')[0] })
        onChange(blob.size ? blob : null)
      }
      rec.current = r
      r.start()
      setSeconds(0)
      setRecording(true)
    } catch {
      setError(t('মাইক্রোফোন চালু করা গেল না। অনুমতি দিন বা লিখে জানান।', 'Could not use the microphone. Allow it, or write a note instead.'))
    }
  }

  return (
    <div className="stack" style={{ gap: 8 }}>
      {recording ? (
        <button type="button" className="btn danger block" onClick={() => rec.current?.stop()}>⏹ {t('থামান', 'Stop')} · {num(seconds)}s / {num(MAX_VOICE_MS / 1000)}s</button>
      ) : (
        <button type="button" className="btn soft block" onClick={start}>🎤 {value ? t('আবার রেকর্ড করুন', 'Record again') : t('মুখে বলুন (১ মিনিট পর্যন্ত)', 'Speak a note (up to 1 minute)')}</button>
      )}
      {url && !recording && (
        <div className="row" style={{ gap: 8 }}>
          <audio src={url} controls style={{ flex: 1, minWidth: 0 }} />
          <button type="button" className="close" aria-label={t('কথা মুছুন', 'Delete voice note')} onClick={() => onChange(null)}>✕</button>
        </div>
      )}
      {error && <div className="notice warn" role="alert">{error}</div>}
    </div>
  )
}
