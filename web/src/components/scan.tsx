'use client'

import { useEffect, useMemo, useRef, useState, type ReactNode } from 'react'
import { ApiError, NET_MESSAGES, upload, uuid, type ApiBody } from '@/lib/api'
import { useApp } from '@/lib/app'
import { compressPhoto } from '@/lib/compress'
import { RETAKE, checkPhoto, type QualityFlag } from '@/lib/photoQuality'
import { useOnline } from '@/lib/network'
import { enqueueScan, scanForm } from '@/lib/scanQueue'
import { isAnalyzing, normalizeScan, pollScan } from '@/lib/scans'
import type { Field, Prediction, Scan } from '@/lib/types'
import { ListenButton } from './ListenButton'
import { Mark } from './picture'
import { FlowDone, HealthPill, Sheet, StepBar, StepNav, dateLabel } from './ui'

const MAX_PHOTOS = 6

type Photo = { id: string; blob: Blob; url: string; flags: QualityFlag[] }
type Phase = 'photos' | 'note' | 'sending' | 'failed' | 'queued' | 'result'

function mb(bytes: number) {
  return (bytes / 1024 / 1024).toFixed(bytes < 1024 * 1024 ? 2 : 1)
}

/**
 * Photos, then an optional note, then the AI's first look and what happens after it.
 * Photos are shrunk on the phone before upload. Offline, they are saved and sent later.
 */
export function ScanSheet({ field, onClose, onDone }: { field: Field; onClose: () => void; onDone: () => void | Promise<void> }) {
  const { t, num, pick, toast, user } = useApp()
  const online = useOnline()
  const camera = useRef<HTMLInputElement>(null)
  const gallery = useRef<HTMLInputElement>(null)
  const [photos, setPhotos] = useState<Photo[]>([])
  const [preparing, setPreparing] = useState(0)
  const [photoError, setPhotoError] = useState('')
  const [note, setNote] = useState('')
  const [phase, setPhase] = useState<Phase>('photos')
  const [progress, setProgress] = useState({ sent: 0, total: 0 })
  const [error, setError] = useState<ApiError | null>(null)
  const [scan, setScan] = useState<Scan | null>(null)
  const [slow, setSlow] = useState(false)
  // One key per attempt: a retry of the same photos reuses it, so the server stores the scan once.
  const key = useRef(uuid())
  const poll = useRef<AbortController | null>(null)
  const alive = useRef(true)
  const urls = useRef<string[]>([])
  const steps = [t('ছবি', 'Photos'), t('সমস্যা', 'Problem'), t('ফলাফল', 'Result')]

  useEffect(() => {
    alive.current = true
    const previews = urls.current // the same array for the component's whole life
    return () => {
      alive.current = false
      poll.current?.abort()
      previews.forEach((u) => URL.revokeObjectURL(u))
    }
  }, [])

  // Different photos or note make a new attempt.
  useEffect(() => { key.current = uuid() }, [photos, note])

  const addFiles = async (files: File[]) => {
    setPhotoError('')
    const take = files.slice(0, Math.max(0, MAX_PHOTOS - photos.length - preparing))
    setPreparing((n) => n + take.length)
    // One at a time: decoding several 12 MP photos at once can crash a low-end phone.
    for (const file of take) {
      try {
        const blob = await compressPhoto(file)
        const flags = await checkPhoto(blob)
        if (!alive.current) return
        const url = URL.createObjectURL(blob)
        urls.current.push(url)
        setPhotos((p) => [...p, { id: uuid(), blob, url, flags }])
      } catch (e) {
        if (alive.current) setPhotoError((e as Error).message)
      } finally {
        if (alive.current) setPreparing((n) => n - 1)
      }
    }
  }

  const removePhoto = (id: string) => setPhotos((p) => p.filter((x) => x.id !== id))

  const saveForLater = async () => {
    if (!user) return
    try {
      await enqueueScan({ key: key.current, userId: user.id, fieldId: field.id, fieldName: field.name, note, photos: photos.map((p) => p.blob) })
      setPhase('queued')
    } catch {
      setError(new ApiError(t('ফোনে জায়গা নেই বা ছবি সংরক্ষণ করা যাচ্ছে না', 'Could not save the photos on this phone'), 0))
      setPhase('failed')
    }
  }

  const send = async () => {
    setError(null)
    if (!navigator.onLine) return saveForLater()
    const blobs = photos.map((p) => p.blob)
    setProgress({ sent: 0, total: blobs.reduce((s, b) => s + b.size, 0) })
    setPhase('sending')
    let result: Scan
    try {
      const { data } = await upload<ApiBody>(`/fields/${field.id}/scans`, scanForm(blobs, note), {
        idempotencyKey: key.current,
        onProgress: (sent, total) => setProgress({ sent, total }),
      })
      result = normalizeScan(data)
    } catch (e) {
      if (!alive.current) return
      setError(e instanceof ApiError ? e : new ApiError(NET_MESSAGES.generic, 0))
      setPhase('failed')
      return
    }
    if (!alive.current) return
    toast(`📸 ${t('ছবি পাঠানো হয়েছে', 'Photos sent')} +${num(20)} XP`)
    setScan(result)
    setPhase('result')
    if (isAnalyzing(result)) {
      const ctrl = new AbortController()
      poll.current = ctrl
      const done = await pollScan(result, { signal: ctrl.signal, onUpdate: (s) => { if (alive.current) setScan(s) } })
      if (alive.current && !ctrl.signal.aborted) { setScan(done.scan); setSlow(done.gaveUp) }
    }
  }

  if (phase === 'result' && scan) {
    const analyzing = isAnalyzing(scan)
    return (
      <Sheet title={analyzing ? t('বিশ্লেষণ চলছে…', 'Analysing…') : t('প্রাথমিক ফলাফল', 'First look')} subtitle={field.name} onClose={onDone}>
        <StepBar
          steps={steps}
          step={3}
          title={analyzing ? t('AI ছবিগুলো দেখছে', 'The AI is checking the photos') : t('প্রাথমিক ফলাফল দেখুন', 'Check the first result')}
          hint={t('এরপর কর্মকর্তা যাচাই করে এই জমিতে পরামর্শ পাঠাবেন।', 'Next, an officer checks this and sends guidance to this land.')}
        />
        {slow && analyzing && (
          <div className="notice info" role="status">
            {t('ফলাফল আসতে দেরি হচ্ছে। ছবি পৌঁছে গেছে; জমির পাতায় পরে ফলাফল দেখবেন, কর্মকর্তাও দেখবেন।', 'The result is taking a while. Your photos arrived; see the result on this land later. The officer will see it too.')}
          </div>
        )}
        <ScanCard scan={scan} />
        <button className="btn block" onClick={onDone}>{t('ঠিক আছে', 'OK')}</button>
      </Sheet>
    )
  }

  if (phase === 'queued') {
    return (
      <Sheet title={t('ছবি সংরক্ষিত', 'Photos saved')} subtitle={field.name} onClose={onClose}>
        <FlowDone
          icon={<Mark name="inbox" frame="empty" />}
          title={t('ইন্টারনেট ফিরলে নিজে থেকেই পাঠানো হবে', 'They will be sent when the internet is back')}
          body={t('ছবিগুলো এই ফোনে রাখা আছে। অ্যাপ বন্ধ করলেও হারাবে না।', 'The photos are kept on this phone, even if you close the app.')}
        >
          <button className="btn block" onClick={onClose}>{t('ঠিক আছে', 'OK')}</button>
        </FlowDone>
      </Sheet>
    )
  }

  if (phase === 'sending' || phase === 'failed') {
    const pct = progress.total ? Math.min(100, Math.round((progress.sent / progress.total) * 100)) : 0
    return (
      <Sheet title={t('ছবি পাঠানো হচ্ছে', 'Sending photos')} subtitle={field.name} onClose={phase === 'failed' ? onClose : () => undefined}>
        <StepBar steps={steps} step={3} title={phase === 'failed' ? t('পাঠানো যায়নি', 'Could not send') : t('ছবি আপলোড হচ্ছে…', 'Uploading photos…')} />
        <div className="card stack">
          <div className="row between">
            <b>{num(photos.length)} {t('টি ছবি', photos.length === 1 ? 'photo' : 'photos')}</b>
            <span className="sub small">{num(mb(progress.sent))} / {num(mb(progress.total))} MB</span>
          </div>
          <div className="progress" role="progressbar" aria-label={t('আপলোড', 'Upload')} aria-valuenow={pct} aria-valuemin={0} aria-valuemax={100}><i style={{ width: `${pct}%` }} /></div>
          <div className="sub small" aria-live="polite">
            {phase === 'failed' ? t('আটকে গেছে', 'Stopped') : pct >= 100 ? t('সার্ভার ছবি গ্রহণ করছে…', 'The server is receiving the photos…') : `${num(pct)}%`}
          </div>
        </div>
        {phase === 'failed' && error && (
          <>
            <div className="notice high" role="alert">{error.message}</div>
            <button className="btn block" onClick={send}>↻ {t('আবার চেষ্টা করুন', 'Try again')}</button>
            {error.network && <button className="btn soft block" onClick={saveForLater}>📥 {t('ফোনে রাখুন, পরে নিজে থেকে পাঠাবে', 'Keep on phone, send later automatically')}</button>}
            <button className="btn soft block" onClick={() => setPhase('note')}>← {t('পেছনে', 'Back')}</button>
          </>
        )}
      </Sheet>
    )
  }

  return (
    <Sheet title={t('ফসলের ছবি পাঠান', 'Send crop photos')} subtitle={`${field.name}${field.cycle ? ` · ${pick(field.cycle)}` : ''}`} onClose={onClose}>
      {phase === 'note' ? (
        <>
          <StepBar steps={steps} step={2} title={t('কোনো সমস্যা দেখছেন?', 'Noticed a problem?')} hint={t('লিখতে পারেন, না চাইলে খালি রেখে পাঠান।', 'Write it here, or leave it empty and send.')} />
          <label className="lbl" htmlFor="scan-note">{t('সমস্যার বিবরণ (ইচ্ছামতো)', 'Describe the problem (optional)')}</label>
          <textarea id="scan-note" className="input" rows={3} maxLength={1000} value={note} onChange={(e) => setNote(e.target.value)} />
          {!online && <div className="notice warn" role="status">📴 {t('এখন ইন্টারনেট নেই। ছবি ফোনে রাখা হবে, সংযোগ ফিরলে নিজে থেকে যাবে।', 'No internet now. The photos stay on the phone and go automatically when the connection is back.')}</div>}
          <StepNav onBack={() => setPhase('photos')} onNext={send} label={online ? `${t('পাঠান', 'Send')} →` : `📥 ${t('সংরক্ষণ করুন', 'Save for later')}`} />
        </>
      ) : (
        <>
          <StepBar steps={steps} step={1} title={t('ফসলের ছবি তুলুন', 'Take crop photos')} hint={t('পাতার কাছ থেকে, আলোতে তুলুন। ভুল ছবি ✕ চেপে সরান।', 'Shoot leaves up close in good light. Press ✕ to remove a photo.')} />
          <input ref={camera} type="file" accept="image/*" capture="environment" hidden aria-hidden tabIndex={-1} onChange={(e) => { addFiles(Array.from(e.target.files ?? [])); e.target.value = '' }} />
          <input ref={gallery} type="file" accept="image/*" multiple hidden aria-hidden tabIndex={-1} onChange={(e) => { addFiles(Array.from(e.target.files ?? [])); e.target.value = '' }} />
          {(photos.length > 0 || preparing > 0) && (
            <ul className="photos photo-picks" aria-label={t('বাছাই করা ছবি', 'Chosen photos')}>
              {photos.map((p, i) => (
                <li key={p.id}>
                  <img src={p.url} alt={`${t('ছবি', 'Photo')} ${num(i + 1)}`} style={p.flags.length ? { outline: '3px solid var(--warn, #c27c0e)' } : undefined} />
                  {p.flags.length > 0 && <span className="photo-flag" aria-hidden>!</span>}
                  <button type="button" className="photo-remove" aria-label={t(`ছবি ${num(i + 1)} সরান`, `Remove photo ${i + 1}`)} onClick={() => removePhoto(p.id)}>✕</button>
                </li>
              ))}
              {Array.from({ length: preparing }, (_, i) => <li key={`p${i}`} className="photo-preparing" aria-label={t('ছবি ছোট করা হচ্ছে', 'Preparing photo')}><span className="spinner" aria-hidden /></li>)}
            </ul>
          )}
          {photoError && <div className="notice high" role="alert">{photoError}</div>}
          {photos.some((p) => p.flags.length) && (
            // A warning, not a block: the officer can still judge a weak photo.
            <div className="notice warn" role="status">
              <span>{[...new Set(photos.flatMap((p) => p.flags))].map((f) => t(RETAKE[f].bn, RETAKE[f].en)).join('। ')}{t('। চাইলে ✕ চেপে আবার তুলুন।', '. Press ✕ and retake if you can.')}</span>
            </div>
          )}
          <button type="button" className="btn soft block" style={{ minHeight: photos.length ? 50 : 130, flexDirection: 'column' }} disabled={photos.length + preparing >= MAX_PHOTOS} onClick={() => camera.current?.click()}>
            {!photos.length && <Mark name="camera" frame="card" />}
            {photos.length ? t('আরও ছবি তুলুন', 'Take another photo') : t('ছবি তুলুন (৬টি পর্যন্ত)', 'Take photos (up to 6)')}
          </button>
          <button type="button" className="btn soft small block" disabled={photos.length + preparing >= MAX_PHOTOS} onClick={() => gallery.current?.click()}>🖼️ {t('গ্যালারি থেকে বাছুন', 'Choose from gallery')}</button>
          <StepNav onNext={() => setPhase('note')} disabled={!photos.length || preparing > 0} />
        </>
      )}
    </Sheet>
  )
}

function sourceLabel(source: string, t: (bn: string, en: string) => string) {
  if (source === 'nova') return 'Nova AI'
  if (source === 'model' || source === 'onnx' || source === 'cropguard') return t('AI মডেল', 'AI model')
  return t('রঙ যাচাই', 'Colour check')
}

function predictionName(p: Prediction, lang: string) {
  return (lang === 'bn' ? p.name_bn ?? p.name_en : p.name_en ?? p.name_bn) ?? p.label.replace(/[_-]+/g, ' ')
}

function StatusPill({ scan }: { scan: Scan }) {
  const { t } = useApp()
  if (scan.status === 'reviewed' && scan.verdict) return <HealthPill status={scan.verdict} />
  if (scan.status === 'analyzing') return <span className="pill" style={{ background: 'var(--tint)', color: 'var(--sage-ink)' }}><span className="spinner small" aria-hidden />{t('বিশ্লেষণ চলছে', 'Analysing')}</span>
  if (scan.status === 'needs_officer') return <span className="pill" style={{ background: 'var(--cream)' }}>👩‍🌾 {t('কর্মকর্তার কাছে পাঠানো', 'Sent to officer')}</span>
  return <span className="pill" style={{ background: 'var(--cream)' }}>⏳ {t('কর্মকর্তার অপেক্ষায়', 'Awaiting officer')}</span>
}

export function ScanCard({ scan: raw, action }: { scan: Scan; action?: ReactNode }) {
  const { t, lang, num } = useApp()
  // Scans also arrive inside other answers (land details, queues) in older shapes.
  const scan = useMemo(() => normalizeScan(raw), [raw])
  const ai = scan.ai
  const name = ai ? (lang === 'bn' ? ai.name_bn : ai.name_en) : ''
  const summary = ai ? (lang === 'bn' ? ai.summary_bn : ai.summary_en) : ''
  const steps = ai ? (lang === 'bn' ? ai.steps_bn : ai.steps_en) : []
  const chemical = ai ? (lang === 'bn' ? ai.chemical_note_bn : ai.chemical_note_en) : ''
  const preds = ai?.predictions ?? []
  const spoken = [name, summary, ...steps, chemical].filter(Boolean).join('। ')

  return (
    <div className="card stack">
      <div className="row between">
        <div className="sub small">{dateLabel(scan.created_at, lang)}{scan.submitted_by ? ` · ${scan.submitted_by}` : ''}</div>
        <StatusPill scan={scan} />
      </div>
      {scan.photos.length > 0 && <div className="photos">{scan.photos.map((p, i) => <img key={p} src={p} alt={`${t('ফসলের ছবি', 'Crop photo')} ${num(i + 1)}`} loading="lazy" decoding="async" />)}</div>}
      {isAnalyzing(scan) && (
        <div className="analyzing" role="status" aria-live="polite">
          <span className="spinner" aria-hidden />
          <span>{t('AI ছবি দেখছে… সাধারণত এক মিনিটের কম লাগে।', 'The AI is checking the photos… usually under a minute.')}</span>
        </div>
      )}
      {(scan.status === 'needs_officer' || (scan.status !== 'reviewed' && ai?.unsure)) && (
        <div className="notice info">{t('AI নিশ্চিত হতে পারেনি, তাই ছবি সরাসরি কর্মকর্তার কাছে গেছে। তিনি দেখে পরামর্শ দেবেন।', 'The AI was unsure, so the photos went straight to the officer, who will advise you.')}</div>
      )}
      {ai && (
        <>
          <div>
            <div className="row between" style={{ alignItems: 'flex-start' }}>
              <b>{name}</b>
              <span className="row" style={{ gap: 6, flex: 'none' }}>
                <span className={`source-badge source-${ai.source}`}>{sourceLabel(ai.source, t)}</span>
                {!preds.length && <span className="sub small">{num(Math.round(ai.confidence * 100))}%</span>}
              </span>
            </div>
            {summary && <div className="sub" style={{ marginTop: 2 }}>{summary}</div>}
          </div>
          {preds.length > 0 && (
            <ul className="preds" aria-label={t('সম্ভাব্য কারণ', 'Likely causes')}>
              {preds.map((p, i) => {
                const pct = Math.round(p.confidence * 100)
                return (
                  <li key={`${p.label}-${i}`}>
                    <span className="pred-name">{predictionName(p, lang)}</span>
                    <span className="pred-bar" aria-hidden><i style={{ width: `${pct}%` }} /></span>
                    <b className="small">{num(pct)}%</b>
                  </li>
                )
              })}
            </ul>
          )}
          {ai.model_version && <div className="sub small">{t('মডেল', 'Model')} {ai.model_version}</div>}
          {steps.length > 0 && <ol style={{ margin: 0, paddingLeft: 20, fontSize: 14 }}>{steps.map((s) => <li key={s}>{s}</li>)}</ol>}
        </>
      )}
      {scan.note && <div className="small" style={{ fontStyle: 'italic' }}>“{scan.note}”</div>}
      {chemical && <div className="sub small">{chemical}</div>}
      {ai && <ListenButton text={spoken} />}
      {action}
    </div>
  )
}
