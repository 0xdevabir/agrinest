'use client'

import Link from 'next/link'
import { useEffect, useState, type ReactNode } from 'react'
import { api, apiRequest } from '@/lib/api'
import { useApp, useData } from '@/lib/app'
import { HEALTH, type Crop, type Field, type Health, type Scan } from '@/lib/types'
import { CropPicture, Mark } from './picture'
import { ScanCard } from './scan'
import { FlowDone, Sheet, StepBar, StepNav, area as areaText } from './ui'

export { ScanCard, ScanSheet } from './scan'

type ActionProps = { field: Field; onClose: () => void; onDone: () => void | Promise<void> }

function today() {
  return new Date().toLocaleDateString('en-CA')
}

/** Runs a save, reporting failures in place so the form keeps what was typed. */
function useSubmit() {
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')
  const run = async (fn: () => Promise<void>) => {
    setBusy(true)
    setError('')
    try { await fn() } catch (e) { setError((e as Error).message) } finally { setBusy(false) }
  }
  return { busy, error, run }
}

const Err = ({ text }: { text: string }) => (text ? <div className="notice high" role="alert">{text}</div> : null)

/** The form an agent fills to register a farmer. */
export function FarmerForm({ label, onBack, onDone }: { label: ReactNode; onBack?: () => void; onDone: (farmer: { id: number; name: string }, linked: boolean) => void | Promise<void> }) {
  const { t } = useApp()
  const [form, setForm] = useState({ name: '', phone: '', village: '', upazila: '', union_name: '' })
  const [requested, setRequested] = useState<string | null>(null)
  const { busy, error, run } = useSubmit()

  const submit = () => run(async () => {
    const { data: res, status } = await apiRequest<{ farmer: { id: number; name: string }; linked: boolean; pending?: boolean; message?: string; message_en?: string }>('/agent/farmers', { body: form })
    // 202: the farmer already has an account, so they must approve this agent first.
    if (status === 202 || res.pending) {
      setRequested((t(res.message ?? '', res.message_en ?? res.message ?? '') || t('কৃষকের কাছে অনুরোধ পাঠানো হয়েছে। তিনি অনুমোদন করলে তালিকায় আসবেন।', 'Request sent to the farmer. They will appear in your list once they approve.')))
      return
    }
    await onDone(res.farmer, res.linked)
  })

  if (requested) {
    return (
      <FlowDone icon={<Mark name="handshake" />} title={t('অনুরোধ পাঠানো হয়েছে', 'Request sent')} body={requested}>
        <button type="button" className="btn soft block" onClick={() => { setRequested(null); setForm({ name: '', phone: '', village: '', upazila: '', union_name: '' }); onBack?.() }}>{onBack ? t('ঠিক আছে', 'OK') : t('আরেকজন যোগ করুন', 'Add another farmer')}</button>
      </FlowDone>
    )
  }

  return (
    <>
      <div><label className="lbl" htmlFor="farmer-name">{t('কৃষকের নাম', "Farmer's name")}</label><input id="farmer-name" className="input" autoFocus maxLength={120} value={form.name} onChange={(e) => setForm({ ...form, name: e.target.value })} /></div>
      <div><label className="lbl" htmlFor="farmer-phone">{t('মোবাইল নম্বর', 'Mobile number')}</label><input id="farmer-phone" className="input" inputMode="tel" maxLength={20} value={form.phone} onChange={(e) => setForm({ ...form, phone: e.target.value })} /></div>
      <div><label className="lbl" htmlFor="farmer-village">{t('গ্রাম', 'Village')}</label><input id="farmer-village" className="input" maxLength={120} value={form.village} onChange={(e) => setForm({ ...form, village: e.target.value })} /></div>
      {/* The union and upazila decide which SAAO and UAO look after this farmer's land. */}
      <div className="grid-2">
        <div><label className="lbl" htmlFor="farmer-union">{t('ইউনিয়ন', 'Union')}</label><input id="farmer-union" className="input" maxLength={80} value={form.union_name} onChange={(e) => setForm({ ...form, union_name: e.target.value })} /></div>
        <div><label className="lbl" htmlFor="farmer-upazila">{t('উপজেলা', 'Upazila')}</label><input id="farmer-upazila" className="input" maxLength={80} value={form.upazila} onChange={(e) => setForm({ ...form, upazila: e.target.value })} /></div>
      </div>
      <Err text={error} />
      <StepNav onBack={onBack} onNext={submit} disabled={!form.name.trim() || !form.phone.trim()} busy={busy} label={label} />
    </>
  )
}

/**
 * Plants a crop in two steps, or corrects the one already growing on a single form.
 * Inside a longer flow, `flow` supplies its steps and `onClose` skips planting for now.
 */
export function PlantSheet({ field, flow, onClose, onDone, onPhotos }: ActionProps & { flow?: { steps: string[]; step: number }; onPhotos?: () => void }) {
  const { t, pick, num, toast } = useApp()
  const { data } = useData<{ crops: Crop[] }>('/catalog')
  const growing = field.cycle
  const [crop, setCrop] = useState(growing?.crop ?? '')
  const [variety, setVariety] = useState(growing?.variety ?? '')
  const [sown, setSown] = useState(growing?.sown_on ?? today())
  const [stage, setStage] = useState<'crop' | 'date' | 'done'>('crop')
  const { busy, error, run } = useSubmit()
  const steps = flow?.steps ?? [t('ফসল', 'Crop'), t('তারিখ', 'Date'), t('শেষ', 'Finish')]
  const chosen = data?.crops.find((c) => c.id === crop)

  const submit = () => run(async () => {
    const body = { crop, variety: variety || null, sown_on: sown }
    if (growing) {
      await api(`/cycles/${growing.id}`, { method: 'PATCH', body })
      toast(`✅ ${t('ফসলের তথ্য হালনাগাদ হয়েছে', 'Crop updated')}`)
      await onDone()
      return
    }
    await api(`/fields/${field.id}/plant`, { body })
    toast(`🌱 ${t('ফসল লাগানো হয়েছে!', 'Crop planted!')} +${num(30)} XP`)
    if (flow) await onDone()
    else setStage('done')
  })

  const remove = () => {
    if (!growing || !window.confirm(t('এই ফসল সরিয়ে ফেলবেন? ফসল তুলে থাকলে "ফসল তুলুন" ব্যবহার করুন।', 'Remove this crop? If you already harvested it, use Harvest instead.'))) return
    run(async () => {
      await api(`/cycles/${growing.id}`, { method: 'DELETE' })
      toast(t('ফসল সরানো হয়েছে', 'Crop removed'))
      await onDone()
    })
  }

  const cropGrid = (
    <div className="grid-2" style={{ gridTemplateColumns: 'repeat(auto-fill, minmax(96px, 1fr))' }}>
      {(data?.crops ?? []).map((c) => (
        <button key={c.id} aria-pressed={crop === c.id} className="card" style={{ border: `2px solid ${crop === c.id ? 'var(--sage)' : 'transparent'}`, cursor: 'pointer', textAlign: 'center', padding: 10 }} onClick={() => { setCrop(c.id); if (!growing) setStage('date') }}>
          <CropPicture crop={c.id} frame="card" alt="" />
          <div className="small" style={{ fontWeight: 600 }}>{pick(c)}</div>
          <div className="sub" style={{ fontSize: 11 }}>{num(c.days)} {t('দিন', 'days')}</div>
        </button>
      ))}
    </div>
  )
  const dateFields = (
    <>
      <div><label className="lbl" htmlFor="sown">{t('কবে লাগিয়েছেন', 'Sowing date')}</label><input id="sown" className="input" type="date" max={today()} value={sown} onChange={(e) => setSown(e.target.value)} /></div>
      <div><label className="lbl" htmlFor="variety">{t('জাত (জানা থাকলে)', 'Variety (if known)')}</label><input id="variety" className="input" maxLength={80} placeholder={t('যেমন: ব্রি ধান২৮', 'e.g. BRRI dhan28')} value={variety} onChange={(e) => setVariety(e.target.value)} /></div>
    </>
  )

  if (growing) {
    return (
      <Sheet title={t('ফসল সম্পাদনা', 'Edit crop')} subtitle={field.name} onClose={onClose}>
        {cropGrid}
        {dateFields}
        <Err text={error} />
        <button className="btn block" disabled={busy || !crop || !sown} onClick={submit}>{busy ? '…' : t('সংরক্ষণ করুন', 'Save')}</button>
        <button className="btn danger block" disabled={busy} onClick={remove}>{t('ফসল সরান', 'Remove crop')}</button>
      </Sheet>
    )
  }

  if (stage === 'done') {
    return (
      <Sheet title={t('ফসল লাগানো হয়েছে', 'Crop planted')} subtitle={field.name} onClose={onDone}>
        <StepBar steps={steps} step={3} title={t('সব ঠিক আছে', 'All set')} />
        <FlowDone icon={<Mark name="seedling" frame="empty" />} title={`${chosen ? pick(chosen) : ''} ${t('যোগ হয়েছে', 'added')}`} body={t('এখন ফসলের ছবি পাঠান, যাতে ফসলের অবস্থা দেখা যায়।', 'Now send crop photos so its health can be checked.')}>
          {onPhotos && <button className="btn block" onClick={onPhotos}>📸 {t('ছবি পাঠান', 'Send photos')}</button>}
          <button className="btn soft block" onClick={onDone}>{t('এখন শেষ', 'Done for now')}</button>
        </FlowDone>
      </Sheet>
    )
  }

  const step = flow?.step ?? (stage === 'crop' ? 1 : 2)
  return (
    <Sheet title={t('ফসলের তথ্য', 'Crop details')} subtitle={field.name} onClose={onClose}>
      {stage === 'crop' ? (
        <>
          <StepBar steps={steps} step={step} title={t('কী ফসল লাগিয়েছেন?', 'What is planted here?')} hint={t('ফসলে ট্যাপ করুন', 'Tap the crop')} />
          {cropGrid}
          {flow && <button className="btn soft block" onClick={onClose}>{t('এখনো লাগানো হয়নি, পরে দেব', 'Not planted yet, add it later')}</button>}
        </>
      ) : (
        <>
          <StepBar steps={steps} step={step} title={<>{chosen && <CropPicture crop={chosen.id} frame="chip" alt="" />}{chosen ? `${pick(chosen)}: ` : ''}{t('কবে লাগিয়েছেন?', 'When was it sown?')}</>} hint={t('তারিখ দিন। জাত জানা না থাকলে খালি রাখুন।', 'Set the date. Leave the variety empty if unknown.')} />
          {dateFields}
          <Err text={error} />
          <StepNav onBack={() => setStage('crop')} onNext={submit} disabled={!crop || !sown} busy={busy} label={`✓ ${t('ফসল সংরক্ষণ করুন', 'Save crop')}`} />
        </>
      )}
    </Sheet>
  )
}

export function EditLandSheet({ field, onClose, onDone, onRedraw, onRemove }: ActionProps & { onRedraw: () => void; onRemove: () => void }) {
  const { t, num, toast } = useApp()
  const [name, setName] = useState(field.name)
  const { busy, error, run } = useSubmit()

  const submit = () => run(async () => {
    await api(`/fields/${field.id}`, { method: 'PATCH', body: { name: name.trim() } })
    toast(`✅ ${t('জমির নাম হালনাগাদ হয়েছে', 'Land name updated')}`)
    await onDone()
  })

  return (
    <Sheet title={t('জমি সম্পাদনা', 'Edit land')} subtitle={`${areaText(field.area_acres, num, t)}`} onClose={onClose}>
      <div><label className="lbl" htmlFor="land-name">{t('জমির নাম', 'Land name')}</label><input id="land-name" className="input" maxLength={80} value={name} onChange={(e) => setName(e.target.value)} /></div>
      <Err text={error} />
      <button className="btn block" disabled={busy || !name.trim() || name.trim() === field.name} onClick={submit}>{busy ? '…' : t('নাম সংরক্ষণ করুন', 'Save name')}</button>
      <button className="btn soft block" disabled={busy} onClick={onRedraw}>📐 {t('জমির সীমানা আবার আঁকুন', 'Redraw boundary')}</button>
      <button className="btn danger block" disabled={busy} onClick={onRemove}>{t('জমি মুছুন', 'Delete land')}</button>
    </Sheet>
  )
}

/** Records the weight, then points to selling the crop or planting the next one. */
export function HarvestSheet({ field, onClose, onDone, onPlant }: ActionProps & { onPlant: () => void }) {
  const { t, num, toast, user } = useApp()
  const [amount, setAmount] = useState('')
  const [finished, setFinished] = useState(false)
  const { busy, error, run } = useSubmit()
  const steps = [t('ওজন', 'Weight'), t('শেষ', 'Finish')]

  const submit = () => run(async () => {
    await api(`/cycles/${field.cycle!.id}/harvest`, { body: { actual_yield_kg: Number(amount) } })
    toast(`🌾 ${t('অভিনন্দন!', 'Congratulations!')} +${num(100)} XP`)
    setFinished(true)
  })

  if (finished) {
    return (
      <Sheet title={t('ফসল তোলা শেষ', 'Harvest finished')} subtitle={field.name} onClose={onDone}>
        <StepBar steps={steps} step={2} title={t('এরপর কী করবেন?', 'What next?')} />
        <FlowDone icon={<Mark name="harvest" frame="empty" />} title={`${num(Number(amount))} ${t('কেজি লেখা হয়েছে', 'kg recorded')}`} body={t('এই তথ্য থেকে পরের মৌসুমের হিসাব আরও ঠিক হবে।', 'This makes next season\'s estimate more accurate.')}>
          {user?.role === 'farmer' && <Link href="/market" className="btn block">🛒 {t('ফসল বিক্রি করুন', 'Sell this crop')}</Link>}
          <button className={`btn block${user?.role === 'farmer' ? ' soft' : ''}`} onClick={onPlant}>🌱 {t('নতুন ফসল লাগান', 'Plant the next crop')}</button>
          <button className="btn soft block" onClick={onDone}>{t('এখন শেষ', 'Done for now')}</button>
        </FlowDone>
      </Sheet>
    )
  }

  return (
    <Sheet title={t('ফসল তুলুন', 'Harvest')} subtitle={field.name} onClose={onClose}>
      <StepBar steps={steps} step={1} title={t('কত ফসল পেলেন?', 'How much did you harvest?')} hint={t('এই তথ্য থেকে শিখে পরের মৌসুমে আপনার জমির হিসাব আরও ঠিক হবে।', 'This teaches the system your land, so next season is more accurate.')} />
      <div><label className="lbl" htmlFor="kg">{t('মোট ওজন (কেজি)', 'Total weight (kg)')}</label><input id="kg" className="input" type="number" inputMode="decimal" min={0} value={amount} onChange={(e) => setAmount(e.target.value)} /></div>
      <Err text={error} />
      <StepNav onNext={submit} disabled={amount === '' || Number(amount) < 0} busy={busy} label={`✓ ${t('ফসল তোলা শেষ', 'Finish harvest')}`} />
    </Sheet>
  )
}

export function GuidanceSheet({ field, onClose, onDone }: ActionProps) {
  const { t } = useApp()
  const [form, setForm] = useState({ title: '', body: '', priority: 'normal', due_on: '' })
  const [stage, setStage] = useState(1)
  const { busy, error, run } = useSubmit()
  const steps = [t('পরামর্শ', 'Advice'), t('সময়', 'Timing'), t('শেষ', 'Finish')]
  const who = field.farmer?.name ?? t('কৃষক', 'The farmer')

  const submit = () => run(async () => {
    await api(`/fields/${field.id}/guidance`, { body: { ...form, due_on: form.due_on || null } })
    setStage(3)
  })

  return (
    <Sheet title={t('কৃষককে পরামর্শ', 'Guidance for the farmer')} subtitle={`${field.farmer?.name ?? ''} · ${field.name}`} onClose={stage === 3 ? onDone : onClose}>
      {stage === 1 && (
        <>
          <StepBar steps={steps} step={1} title={t('কৃষককে কী করতে হবে?', 'What should the farmer do?')} hint={t('ছোট শিরোনাম ও বিস্তারিত লিখুন', 'Write a short title and the details')} />
          <label className="lbl" htmlFor="g-title">{t('কী করতে হবে (ছোট করে)', 'What to do (short)')}</label>
          <input id="g-title" className="input" maxLength={120} value={form.title} onChange={(e) => setForm({ ...form, title: e.target.value })} />
          <label className="lbl" htmlFor="g-body">{t('বিস্তারিত', 'Details')}</label>
          <textarea id="g-body" className="input" rows={4} maxLength={2000} value={form.body} onChange={(e) => setForm({ ...form, body: e.target.value })} />
          <StepNav onNext={() => setStage(2)} disabled={!form.title.trim() || !form.body.trim()} />
        </>
      )}
      {stage === 2 && (
        <>
          <StepBar steps={steps} step={2} title={t('কত তাড়াতাড়ি করতে হবে?', 'How soon is it needed?')} hint={t('জরুরি হলে চিহ্নিত করুন। শেষ তারিখ ঐচ্ছিক।', 'Mark it if urgent. The due date is optional.')} />
          <div className="row">
            <button className={`chip${form.priority === 'urgent' ? ' on' : ''}`} style={{ background: form.priority === 'urgent' ? 'var(--urgent)' : undefined }} aria-pressed={form.priority === 'urgent'} onClick={() => setForm({ ...form, priority: form.priority === 'urgent' ? 'normal' : 'urgent' })}>🚨 {t('জরুরি', 'Urgent')}</button>
            <input className="input grow" type="date" min={today()} aria-label={t('শেষ তারিখ', 'Due date')} value={form.due_on} onChange={(e) => setForm({ ...form, due_on: e.target.value })} />
          </div>
          <Err text={error} />
          <StepNav onBack={() => setStage(1)} onNext={submit} busy={busy} label={`${t('পাঠান', 'Send')} →`} />
        </>
      )}
      {stage === 3 && (
        <>
          <StepBar steps={steps} step={3} title={t('পরামর্শ পাঠানো হয়েছে', 'Guidance sent')} />
          <FlowDone icon={<Mark name="done" frame="empty" />} title={t(`${who} এটি জমিতে দেখবেন`, `${who} will see this on the land`)} body={t('কাজ শেষ করে তিনি "করেছি" চাপবেন।', 'They press "Done" once the work is finished.')}>
            <button className="btn block" onClick={onDone}>{t('ঠিক আছে', 'OK')}</button>
          </FlowDone>
        </>
      )}
    </Sheet>
  )
}

const VERDICTS: Exclude<Health, 'unknown'>[] = ['healthy', 'watch', 'treat', 'urgent']

/** Look at the scan, decide, correct the message, send. */
type CopilotDraft = { verdict: Exclude<Health, 'unknown'>; diagnosis: string | null; title_bn: string; title_en: string; body_bn: string; body_en: string; reasons: string[] }

const REASONS: Record<string, { bn: string; en: string }> = {
  officer_diagnosis: { bn: 'আপনার রোগ নির্ণয়', en: 'your diagnosis' },
  ai_model: { bn: 'নিজস্ব AI মডেল', en: 'our AI model' },
  ai_vision: { bn: 'Nova AI', en: 'Nova AI' },
  'ai_color-rules': { bn: 'রঙ পরীক্ষা', en: 'colour check' },
  weather_risk: { bn: 'আবহাওয়া ঝুঁকি', en: 'weather risk' },
  repeat_problem: { bn: 'আগেও একই সমস্যা', en: 'same problem before' },
  ai_unsure: { bn: 'AI নিশ্চিত নয়', en: 'AI unsure' },
}

export function ReviewSheet({ scan, onClose, onDone }: { scan: Scan; onClose: () => void; onDone: () => void | Promise<void> }) {
  const { t, lang } = useApp()
  const suggested: Exclude<Health, 'unknown'> = ({ none: 'healthy', low: 'watch', medium: 'treat', high: 'urgent' } as const)[(scan.ai?.severity ?? 'low') as 'none'] ?? 'watch'
  const [verdict, setVerdict] = useState<Exclude<Health, 'unknown'>>(suggested)
  const catalog = useData<{ diseases?: { id: string; en: string; bn: string }[] }>('/catalog')
  // Pre-filled with the AI's label; the officer confirms or corrects it, which trains the next model.
  const [diagnosis, setDiagnosis] = useState(scan.ai?.label && scan.ai.label !== 'unknown' ? scan.ai.label : '')
  const [title, setTitle] = useState((lang === 'bn' ? scan.ai?.name_bn : scan.ai?.name_en) ?? '')
  const [body, setBody] = useState(((lang === 'bn' ? scan.ai?.steps_bn : scan.ai?.steps_en) ?? []).join('\n'))
  const [stage, setStage] = useState(1)
  const { busy, error, run } = useSubmit()
  const steps = [t('দেখুন', 'Check'), t('সিদ্ধান্ত', 'Verdict'), t('বার্তা', 'Message'), t('শেষ', 'Finish')]
  // G2 Copilot: a draft built from BRRI/DAE steps and this field's record. It follows the officer's
  // diagnosis until they type their own message; then their words are kept.
  const [draft, setDraft] = useState<CopilotDraft | null>(null)
  const [edited, setEdited] = useState(false)
  useEffect(() => {
    let live = true
    api<{ draft: CopilotDraft }>(`/scans/${scan.id}/draft${diagnosis ? `?diagnosis=${diagnosis}` : ''}`)
      .then(({ draft: d }) => {
        if (!live) return
        setDraft(d)
        setVerdict(d.verdict)
        if (!edited) {
          setTitle(lang === 'bn' ? d.title_bn : d.title_en)
          setBody(lang === 'bn' ? d.body_bn : d.body_en)
        }
      })
      .catch(() => undefined) // the AI's own pre-fill stays
    return () => { live = false }
    // eslint-disable-next-line react-hooks/exhaustive-deps -- redraft only when the diagnosis changes
  }, [scan.id, diagnosis])
  const who = scan.field?.farmer?.name ?? t('কৃষক', 'The farmer')

  const submit = () => run(async () => {
    await api(`/scans/${scan.id}/review`, { body: { verdict, title, body, diagnosis: diagnosis || null } })
    setStage(4)
  })

  return (
    <Sheet title={t('রিভিউ করুন', 'Review scan')} subtitle={scan.field ? `${scan.field.farmer?.name} · ${scan.field.name}` : undefined} onClose={stage === 4 ? onDone : onClose}>
      {stage === 1 && (
        <>
          <StepBar steps={steps} step={1} title={t('ছবি ও AI-এর ধারণা দেখুন', 'Check the photos and the AI finding')} />
          <ScanCard scan={scan} />
          {draft && (
            <div className="card" style={{ marginTop: 10 }}>
              <div className="sub small">🤖 {t('কপাইলট খসড়া', 'Copilot draft')} · {draft.reasons.map((r) => { const l = REASONS[r] ?? (r.startsWith('ai_') ? { bn: 'AI-এর ধারণা', en: 'AI finding' } : { bn: r, en: r }); return t(l.bn, l.en) }).join(' · ')}</div>
              <b>{t(HEALTH[draft.verdict].bn, HEALTH[draft.verdict].en)} — {title}</b>
              <p className="small" style={{ whiteSpace: 'pre-line', marginTop: 4 }}>{body}</p>
              <button className="btn block" style={{ marginTop: 8 }} disabled={busy || !title.trim() || !body.trim()} onClick={submit}>{busy ? '…' : t('খসড়া ঠিক আছে, পাঠান', 'Draft is right, send it')}</button>
              <Err text={error} />
            </div>
          )}
          <StepNav onNext={() => setStage(2)} label={draft ? `${t('বদলে পাঠাব', 'Change it')} →` : undefined} />
        </>
      )}
      {stage === 2 && (
        <>
          <StepBar steps={steps} step={2} title={t('ফসলের অবস্থা কেমন?', 'What is the crop\'s condition?')} hint={t('AI-এর ধারণা অনুযায়ী আগে থেকে বাছাই করা। প্রয়োজনে বদলান।', 'Pre-selected from the AI finding. Change it if needed.')} />
          <div className="grid-2">
            {VERDICTS.map((v) => (
              <button key={v} aria-pressed={verdict === v} className="btn small" style={{ background: verdict === v ? HEALTH[v].text : `${HEALTH[v].color}22`, color: verdict === v ? '#fff' : HEALTH[v].text }} onClick={() => setVerdict(v)}>{t(HEALTH[v].bn, HEALTH[v].en)}</button>
            ))}
          </div>
          <label className="lbl" htmlFor="review-diagnosis">{t('রোগ/সমস্যা (AI ঠিক হলে রাখুন, ভুল হলে বদলান)', 'Diagnosis (keep it if the AI is right, change it if not)')}</label>
          <select id="review-diagnosis" className="input" value={diagnosis} onChange={(e) => setDiagnosis(e.target.value)}>
            <option value="">{t('বলা যাচ্ছে না', 'Cannot tell')}</option>
            {(catalog.data?.diseases ?? []).filter((d) => d.id !== 'unknown').map((d) => <option key={d.id} value={d.id}>{t(d.bn, d.en)}</option>)}
          </select>
          <StepNav onBack={() => setStage(1)} onNext={() => setStage(3)} />
        </>
      )}
      {stage === 3 && (
        <>
          <StepBar steps={steps} step={3} title={t('কৃষকের জন্য বার্তা', 'Message for the farmer')} hint={t('AI-এর খসড়া থেকে শুরু। পাঠানোর আগে সংশোধন করুন।', 'Pre-filled from the AI draft. Correct it before sending.')} />
          <input className="input" maxLength={120} aria-label={t('শিরোনাম', 'Title')} value={title} onChange={(e) => { setEdited(true); setTitle(e.target.value) }} />
          <textarea className="input" rows={5} maxLength={2000} aria-label={t('পরামর্শ', 'Guidance')} value={body} onChange={(e) => { setEdited(true); setBody(e.target.value) }} />
          <Err text={error} />
          <StepNav onBack={() => setStage(2)} onNext={submit} disabled={!title.trim() || !body.trim()} busy={busy} label={`${t('কৃষককে পাঠান', 'Send to farmer')} →`} />
        </>
      )}
      {stage === 4 && (
        <>
          <StepBar steps={steps} step={4} title={t('রিভিউ পাঠানো হয়েছে', 'Review sent')} />
          <FlowDone icon={<Mark name="done" frame="empty" />} title={t(`${who} পরামর্শ পেয়েছেন`, `${who} has the guidance`)} body={t('এই স্ক্যান রিভিউ তালিকা থেকে সরে গেছে।', 'This scan has left the review queue.')}>
            <button className="btn block" onClick={onDone}>{t('ঠিক আছে', 'OK')}</button>
          </FlowDone>
        </>
      )}
    </Sheet>
  )
}
