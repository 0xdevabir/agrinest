'use client'

import { useRouter } from 'next/navigation'
import { useEffect, useState, type FormEvent } from 'react'
import { FieldBackdrop } from '@/components/FieldBackdrop'
import { CropPicture, Mark, type MarkName } from '@/components/picture'
import { Segmented, StepBar } from '@/components/ui'
import { api } from '@/lib/api'
import { useApp, type Session } from '@/lib/app'

// Demo accounts have random passwords; the server signs them in only when DEMO_LOGIN=true.
const DEMO: { role: string; mark: MarkName; bn: string; en: string }[] = [
  { role: 'farmer', mark: 'farmer', bn: 'কৃষক', en: 'Farmer' },
  { role: 'agent', mark: 'agent', bn: 'এজেন্ট', en: 'Agent' },
  { role: 'officer', mark: 'officer', bn: 'জেলা কর্মকর্তা', en: 'District officer' },
  { role: 'uao', mark: 'officer', bn: 'উপজেলা কর্মকর্তা', en: 'Upazila officer' },
  { role: 'saao', mark: 'officer', bn: 'ইউনিয়ন (SAAO)', en: 'Union (SAAO)' },
  { role: 'buyer', mark: 'buyer', bn: 'ক্রেতা', en: 'Buyer' },
  { role: 'admin', mark: 'admin', bn: 'প্রশাসক', en: 'Admin' },
]

type Division = { id: string; en: string; bn: string; districts: { en: string; bn: string }[] }

const PHONE_PATTERN = '^(?:\\+?88)?01[3-9][0-9]{8}$'

export default function LoginPage() {
  const { t, lang, setLang, signIn, user, ready } = useApp()
  const router = useRouter()
  const [mode, setMode] = useState<'login' | 'register'>('login')
  const [role, setRole] = useState<'farmer' | 'buyer'>('farmer')
  const [form, setForm] = useState({ name: '', phone: '', password: '', district: '', upazila: '', union_name: '', village: '', organization: '', buyer_type: 'broker' })
  const [error, setError] = useState('')
  const [busy, setBusy] = useState(false)
  const [step, setStep] = useState(1)
  const steps = [t('ধরন', 'Type'), t('তথ্য', 'Details'), t('এলাকা', 'Area')]

  const [demoRoles, setDemoRoles] = useState<string[]>([])
  const [divisions, setDivisions] = useState<Division[]>([])

  useEffect(() => { if (ready && user) router.replace('/') }, [ready, user, router])

  // Both are public and optional: without them the page still signs people in.
  useEffect(() => {
    api<{ demo: boolean; demo_roles: string[] }>('/auth/config')
      .then((c) => setDemoRoles(c.demo ? c.demo_roles : []))
      .catch(() => setDemoRoles([]))
    api<{ divisions: Division[] }>('/districts')
      .then((d) => setDivisions(d.divisions))
      .catch(() => setDivisions([]))
  }, [])

  const demos = DEMO.filter((d) => demoRoles.includes(d.role))

  const set = (k: keyof typeof form) => (e: { target: { value: string } }) => setForm({ ...form, [k]: e.target.value })

  const enter = async (path: string, body: unknown) => {
    setBusy(true)
    setError('')
    try {
      const data = await api<Session>(path, { body })
      signIn(data.token, data.user)
      router.replace('/')
    } catch (e) {
      setError((e as Error).message)
    } finally {
      setBusy(false)
    }
  }

  const submit = (e: FormEvent) => {
    e.preventDefault()
    if (mode === 'login') enter('/auth/login', { phone: form.phone, password: form.password })
    else if (step < 3) setStep(step + 1)
    else enter('/auth/register', { ...form, role, buyer_type: role === 'buyer' ? form.buyer_type : null })
  }

  return (
    <div className="login">
      <FieldBackdrop />
      <div className="login-card" style={{ color: '#fff', marginBottom: 'auto', paddingTop: 'calc(env(safe-area-inset-top) + 8vh)' }}>
        <div className="row between">
          <div aria-hidden><CropPicture crop="rice" frame="hero" alt="" /></div>
          <button className="btn small soft" style={{ color: '#fff', background: 'rgba(255,255,255,.18)' }} onClick={() => setLang(lang === 'bn' ? 'en' : 'bn')}>{lang === 'bn' ? 'English' : 'বাংলা'}</button>
        </div>
        <h1 style={{ fontSize: 42, fontWeight: 700, letterSpacing: '-.03em', lineHeight: 1.1, marginTop: 10 }}>AgriNest</h1>
        <p style={{ fontSize: 18, opacity: .9, marginTop: 6 }}>{t('আপনার জমি, আপনার ফসল, আপনার খেলা।', 'Your land, your crops, your game.')}</p>
      </div>

      <form className="login-card card stack" onSubmit={submit} style={{ marginTop: 24 }}>
        <Segmented value={mode} onChange={(m) => { setMode(m); setStep(1); setError('') }} options={[{ id: 'login', label: t('প্রবেশ', 'Sign in') }, { id: 'register', label: t('নতুন অ্যাকাউন্ট', 'New account') }]} />
        {mode === 'login' && (
          <>
            <input className="input" required inputMode="tel" aria-label={t('মোবাইল নম্বর', 'Mobile number')} placeholder={t('মোবাইল নম্বর', 'Mobile number')} autoComplete="tel" value={form.phone} onChange={set('phone')} />
            <input className="input" required type="password" aria-label={t('পাসওয়ার্ড', 'Password')} placeholder={t('পাসওয়ার্ড', 'Password')} autoComplete="current-password" value={form.password} onChange={set('password')} />
          </>
        )}
        {mode === 'register' && step === 1 && (
          <>
            <StepBar steps={steps} step={1} title={t('আপনি কে?', 'Who are you?')} hint={t('আপনার অ্যাকাউন্ট কী কাজে লাগবে তা বেছে নিন', 'Choose what you will use the account for')} />
            <Segmented value={role} onChange={setRole} options={[{ id: 'farmer', label: t('আমি কৃষক', "I'm a farmer") }, { id: 'buyer', label: t('আমি ক্রেতা', "I'm a buyer") }]} />
          </>
        )}
        {mode === 'register' && step === 2 && (
          <>
            <StepBar steps={steps} step={2} title={t('আপনার তথ্য দিন', 'Enter your details')} hint={t('মোবাইল নম্বর ও পাসওয়ার্ড দিয়ে পরে প্রবেশ করবেন', 'You will sign in with this mobile number and password')} />
            <input className="input" required aria-label={t('আপনার নাম', 'Your name')} placeholder={t('আপনার নাম', 'Your name')} autoComplete="name" value={form.name} onChange={set('name')} />
            <input className="input" required inputMode="tel" pattern={PHONE_PATTERN} title={t('১১ সংখ্যার মোবাইল নম্বর, যেমন 017XXXXXXXX', '11-digit mobile number, like 017XXXXXXXX')} aria-label={t('মোবাইল নম্বর', 'Mobile number')} placeholder={t('মোবাইল নম্বর (017XXXXXXXX)', 'Mobile number (017XXXXXXXX)')} autoComplete="tel" value={form.phone} onChange={set('phone')} />
            <input className="input" required type="password" minLength={8} aria-label={t('পাসওয়ার্ড', 'Password')} placeholder={t('পাসওয়ার্ড (অন্তত ৮ অক্ষর)', 'Password (at least 8 characters)')} autoComplete="new-password" value={form.password} onChange={set('password')} />
          </>
        )}
        {mode === 'register' && step === 3 && (
          <>
            <StepBar steps={steps} step={3} title={role === 'farmer' ? t('আপনার এলাকা', 'Your area') : t('আপনার ব্যবসা', 'Your business')} hint={role === 'farmer' ? t('এরপর মানচিত্রে আপনার প্রথম জমি আঁকবেন', 'Next you will draw your first land on the map') : t('এরপর বাজারে ফসলের দর দেখবেন', 'Next you will see crop prices in the market')} />
            {divisions.length > 0 ? (
              <select className="input" required aria-label={t('জেলা', 'District')} value={form.district} onChange={set('district')}>
                <option value="" disabled>{t('জেলা বেছে নিন', 'Choose your district')}</option>
                {divisions.map((div) => (
                  <optgroup key={div.id} label={t(div.bn, div.en)}>
                    {div.districts.map((d) => <option key={d.en} value={d.en}>{t(d.bn, d.en)}</option>)}
                  </optgroup>
                ))}
              </select>
            ) : (
              <input className="input" required aria-label={t('জেলা', 'District')} placeholder={t('জেলা', 'District')} value={form.district} onChange={set('district')} />
            )}
            {role === 'farmer' && (
              <>
                {/* The upazila and union decide which UAO and SAAO look after the farmer's land. */}
                <input className="input" aria-label={t('উপজেলা', 'Upazila')} placeholder={t('উপজেলা', 'Upazila')} maxLength={80} value={form.upazila} onChange={set('upazila')} />
                <input className="input" aria-label={t('ইউনিয়ন', 'Union')} placeholder={t('ইউনিয়ন', 'Union')} maxLength={80} value={form.union_name} onChange={set('union_name')} />
                <input className="input" placeholder={t('গ্রাম', 'Village')} value={form.village} onChange={set('village')} />
              </>
            )}
            {role === 'buyer' && (
              <>
                <select className="input" aria-label={t('ক্রেতার ধরন', 'Buyer type')} value={form.buyer_type} onChange={set('buyer_type')}>
                  <option value="broker">{t('ব্যবসায়ী / ব্রোকার', 'Broker')}</option>
                  <option value="company">{t('কোম্পানি', 'Company')}</option>
                </select>
                <input className="input" placeholder={t('প্রতিষ্ঠানের নাম', 'Organization')} value={form.organization} onChange={set('organization')} />
              </>
            )}
          </>
        )}
        {error && <div className="notice high" role="alert">{error}</div>}
        <div className="row">
          {mode === 'register' && step > 1 && <button type="button" className="btn soft" disabled={busy} onClick={() => { setStep(step - 1); setError('') }}>← {t('পেছনে', 'Back')}</button>}
          <button className="btn grow" disabled={busy}>{busy ? '…' : mode === 'login' ? t('প্রবেশ করুন', 'Sign in') : step < 3 ? `${t('পরের ধাপ', 'Next')} →` : t('শুরু করুন', 'Get started')}</button>
        </div>

        {mode === 'login' && demos.length > 0 && (
          <div>
            <div className="sub small" style={{ textAlign: 'center', marginBottom: 8 }}>{t('ডেমো হিসেবে দেখুন', 'Try a demo account')}</div>
            <div className="grid-2" style={{ gridTemplateColumns: `repeat(${Math.min(demos.length, 4)}, 1fr)` }}>
              {demos.map((d) => (
                <button type="button" key={d.role} aria-label={t(`ডেমো ${d.bn} হিসেবে প্রবেশ`, `Sign in as demo ${d.en}`)} className="btn soft small" style={{ flexDirection: 'column', gap: 0, padding: '8px 2px', minHeight: 62, fontSize: 12 }} disabled={busy} onClick={() => enter(`/auth/demo/${d.role}`, {})}>
                  <Mark name={d.mark} frame="demo" />{t(d.bn, d.en)}
                </button>
              ))}
            </div>
          </div>
        )}
      </form>
    </div>
  )
}
