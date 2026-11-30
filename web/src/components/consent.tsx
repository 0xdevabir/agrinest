'use client'

import Link from 'next/link'
import { useEffect, useState } from 'react'
import { api } from '@/lib/api'
import { useApp, useData } from '@/lib/app'
import type { Consent, ConsentPurpose, Consents } from '@/lib/types'
import { Sheet } from './ui'

/** What each purpose means in practice, and what happens if it is off. */
export const CONSENT_DETAIL: Record<ConsentPurpose, { bn: string; en: string }> = {
  sms: {
    bn: 'স্ক্যানের ফল, ঝড়-বৃষ্টির সতর্কতা ও ক্রেতার দরের খবর আপনার মোবাইলে SMS আসবে। বন্ধ রাখলে খবরগুলো শুধু অ্যাপের "বিজ্ঞপ্তি" পাতায় দেখবেন।',
    en: 'Scan results, storm warnings and buyer offers are sent to your phone by SMS. If off, you see them only on the Notifications page in the app.',
  },
  location: {
    bn: 'আপনার জমির অবস্থান দিয়ে ঠিক আপনার এলাকার আবহাওয়া ও মানচিত্র দেখানো হয়। কর্মকর্তারা শুধু উপজেলা পর্যন্ত মোট হিসাব দেখেন।',
    en: 'Your field location gives weather and maps for exactly your area. Area reports never go below upazila level.',
  },
  photo_training: {
    bn: 'আপনার ফসলের ছবি নাম, ফোন ও অবস্থানের তথ্য (EXIF) মুছে রোগ চেনার মডেল উন্নত করতে ব্যবহার হবে। বন্ধ রাখলেও স্ক্যান আগের মতোই কাজ করবে।',
    en: 'Your crop photos, with name, phone and location data (EXIF) removed, help improve the disease model. Scans work the same if this is off.',
  },
}

const askedKey = (userId: number) => `agrinest.consent.asked.${userId}`

/** An on/off switch with a visible label, for one consent purpose. */
export function ConsentSwitch({ consent, checked, busy, onChange }: { consent: Consent; checked: boolean; busy?: boolean; onChange: (v: boolean) => void }) {
  const { t, pick } = useApp()
  const id = `consent-${consent.purpose}`
  return (
    <div className="cell consent-row">
      <div className="grow">
        <b id={`${id}-label`} style={{ display: 'block' }}>{pick(consent.label)}</b>
        <span id={`${id}-desc`} className="sub small" style={{ display: 'block', marginTop: 2 }}>{t(CONSENT_DETAIL[consent.purpose].bn, CONSENT_DETAIL[consent.purpose].en)}</span>
      </div>
      <button
        type="button"
        role="switch"
        className="switch"
        aria-checked={checked}
        aria-labelledby={`${id}-label`}
        aria-describedby={`${id}-desc`}
        disabled={busy}
        onClick={() => onChange(!checked)}
      />
    </div>
  )
}

/**
 * Asks once, right after the first sign-in, when the user has never answered any consent.
 * Everything starts off; nothing is assumed (PDPO 2025). "Later" also counts as asked.
 */
export function ConsentGate() {
  const { t, num, user, toast } = useApp()
  const [asked, setAsked] = useState(true)
  useEffect(() => {
    if (!user || user.role === 'admin') return
    try { setAsked(!!localStorage.getItem(askedKey(user.id))) } catch { setAsked(true) }
  }, [user])
  const { data } = useData<Consents>(user && !asked ? '/consents' : null)
  const [choice, setChoice] = useState<Partial<Record<ConsentPurpose, boolean>>>({})
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')

  if (!user || asked || !data) return null
  // Someone who has answered any purpose before (on another phone, say) is not asked again.
  if (data.consents.some((c) => c.version !== null)) return null

  const done = () => {
    try { localStorage.setItem(askedKey(user.id), new Date().toISOString()) } catch { /* asked again next time */ }
    setAsked(true)
  }
  const save = async () => {
    setBusy(true)
    setError('')
    try {
      for (const c of data.consents) if (choice[c.purpose]) await api('/consents', { body: { purpose: c.purpose, granted: true } })
      toast(`✅ ${t('আপনার পছন্দ সংরক্ষিত হয়েছে', 'Your choices are saved')}`)
      done()
    } catch (e) { setError((e as Error).message) } finally { setBusy(false) }
  }

  return (
    <Sheet title={t('আপনার তথ্য, আপনার সিদ্ধান্ত', 'Your data, your choice')} subtitle={t(`সম্মতি সংস্করণ ${num(data.version)}`, `Consent version ${data.version}`)} onClose={done}>
      <p className="sub">{t('কোন কাজে আপনার তথ্য ব্যবহার হবে, তা আপনি ঠিক করুন। সবকিছু বন্ধ রেখেও অ্যাপ চলবে। পরে "আরও → গোপনীয়তা ও সম্মতি" থেকে বদলাতে পারবেন।', 'Choose what your data may be used for. The app works with everything off. You can change this later under More → Privacy & consent.')}</p>
      <div className="group">
        {data.consents.map((c) => <ConsentSwitch key={c.purpose} consent={c} checked={!!choice[c.purpose]} busy={busy} onChange={(v) => setChoice({ ...choice, [c.purpose]: v })} />)}
      </div>
      {error && <div className="notice high" role="alert">{error}</div>}
      <div className="row">
        <button type="button" className="btn soft" disabled={busy} onClick={done}>{t('পরে', 'Later')}</button>
        <button type="button" className="btn grow" disabled={busy} onClick={save}>{busy ? '…' : t('সংরক্ষণ করুন', 'Save')}</button>
      </div>
      <Link href="/privacy" className="sub small" style={{ textAlign: 'center', textDecoration: 'underline' }} onClick={done}>{t('বিস্তারিত ও তথ্য মুছে ফেলা', 'Details and deleting your data')}</Link>
    </Sheet>
  )
}
