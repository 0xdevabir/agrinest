'use client'

import { useRouter } from 'next/navigation'
import { useState } from 'react'
import { ConsentSwitch } from '@/components/consent'
import { CachedBadge } from '@/components/network'
import { Sheet, Skeletons, dateLabel } from '@/components/ui'
import { api, apiRequest } from '@/lib/api'
import { useApp, useData } from '@/lib/app'
import type { Consent, Consents } from '@/lib/types'

export default function PrivacyPage() {
  const { t, num, lang, toast } = useApp()
  const { data, error, cachedAt, reload } = useData<Consents>('/consents')
  const [saving, setSaving] = useState<string | null>(null)
  const [deleting, setDeleting] = useState(false)

  const change = async (c: Consent, granted: boolean) => {
    setSaving(c.purpose)
    try {
      const res = await api<{ message: string; message_en: string }>('/consents', { body: { purpose: c.purpose, granted } })
      toast(t(res.message, res.message_en))
      await reload()
    } catch (e) { toast((e as Error).message) } finally { setSaving(null) }
  }

  const since = (c: Consent) => {
    if (c.granted && c.granted_at) return t(`${dateLabel(c.granted_at, lang)} থেকে চালু · সংস্করণ ${num(c.version ?? '')}`, `On since ${dateLabel(c.granted_at, lang)} · version ${c.version}`)
    if (c.withdrawn_at) return t(`${dateLabel(c.withdrawn_at, lang)} তারিখে বন্ধ করা হয়েছে`, `Turned off on ${dateLabel(c.withdrawn_at, lang)}`)
    return t('কখনো চালু করা হয়নি', 'Never turned on')
  }

  return (
    <div className="page">
      <h1 className="large-title">{t('গোপনীয়তা ও সম্মতি', 'Privacy & consent')}</h1>
      <p className="sub">{t('ব্যক্তিগত উপাত্ত সুরক্ষা অধ্যাদেশ ২০২৫ অনুযায়ী প্রতিটি কাজের জন্য আলাদা সম্মতি নেওয়া হয়। যেকোনো সময় বন্ধ করতে পারবেন।', 'Under the Personal Data Protection Ordinance 2025 we ask for each use separately. You can turn any of them off at any time.')}</p>

      <div style={{ margin: '12px 0' }}><CachedBadge cachedAt={cachedAt} /></div>
      {error && !data && <div className="notice high" role="alert">{error}</div>}
      {!data && !error && <Skeletons n={3} />}
      {data && (
        <>
          <div className="group">
            {data.consents.map((c) => (
              <div key={c.purpose}>
                <ConsentSwitch consent={c} checked={c.granted} busy={saving !== null || !!cachedAt} onChange={(v) => change(c, v)} />
                <div className="sub small" style={{ padding: '0 16px 12px' }}>{saving === c.purpose ? t('সংরক্ষণ হচ্ছে…', 'Saving…') : since(c)}</div>
              </div>
            ))}
          </div>
          <p className="sub small" style={{ marginTop: 8 }}>{t(`বর্তমান সম্মতির সংস্করণ: ${num(data.version)}`, `Current consent version: ${data.version}`)}</p>
        </>
      )}

      <h2 className="section-title">{t('আপনার তথ্য', 'Your data')}</h2>
      <ul className="sub small" style={{ margin: '0 0 12px', paddingLeft: 18 }}>
        <li>{t('আপনার ছবি গোপন থাকে; ছবি থেকে অবস্থান ও ফোনের তথ্য (EXIF) মুছে ফেলা হয়।', 'Your photos are private; location and phone data (EXIF) is removed from them.')}</li>
        <li>{t('আপনার ফোন নম্বর শুধু যাঁদের কাজে দরকার তাঁরাই দেখতে পান।', 'Your phone number is visible only to the people whose work needs it.')}</li>
        <li>{t('সরকারি প্রতিবেদনে উপজেলার নিচে কোনো তথ্য দেখানো হয় না।', 'Government reports never show anything below upazila level.')}</li>
      </ul>
      <button className="btn danger block" onClick={() => setDeleting(true)}>{t('আমার তথ্য মুছে ফেলুন', 'Delete my data')}</button>

      {deleting && <DeleteSheet onClose={() => setDeleting(false)} />}
    </div>
  )
}

/** Two clear steps, so nobody deletes their account by a stray tap. */
function DeleteSheet({ onClose }: { onClose: () => void }) {
  const { t, user, signOut, toast } = useApp()
  const router = useRouter()
  const [reason, setReason] = useState('')
  const [typed, setTyped] = useState('')
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')
  const [pending, setPending] = useState<string | null>(null)
  const word = t('মুছুন', 'DELETE')
  const simple = user?.role === 'farmer' || user?.role === 'buyer'

  const submit = async () => {
    setBusy(true)
    setError('')
    try {
      const { data } = await apiRequest<{ status: 'anonymised' | 'pending_review'; message: string; message_en: string }>('/me/delete-request', { body: { confirm: true, reason: reason.trim() || null } })
      const message = t(data.message, data.message_en)
      if (data.status === 'anonymised') {
        // The server has already revoked every token, so sign out here without calling it.
        toast(message)
        await signOut({ local: true })
        router.replace('/login')
        return
      }
      setPending(message)
    } catch (e) { setError((e as Error).message) } finally { setBusy(false) }
  }

  if (pending) {
    return (
      <Sheet title={t('অনুরোধ পাওয়া গেছে', 'Request received')} onClose={onClose}>
        <div className="notice info" role="status">{pending}</div>
        <button className="btn block" onClick={onClose}>{t('ঠিক আছে', 'OK')}</button>
      </Sheet>
    )
  }

  return (
    <Sheet title={t('আমার তথ্য মুছে ফেলুন', 'Delete my data')} onClose={onClose}>
      <div className="notice high" role="alert">
        <span aria-hidden>⚠️</span>
        <div className="stack" style={{ gap: 6 }}>
          <b>{t('এটি আর ফেরানো যাবে না।', 'This cannot be undone.')}</b>
          {simple ? (
            <>
              <span>{t('আপনার নাম, ফোন নম্বর ও গ্রাম মুছে যাবে, সব সম্মতি বন্ধ হবে এবং আপনি এখনই বের হয়ে যাবেন।', 'Your name, phone number and village are erased, all consents are withdrawn and you are signed out now.')}</span>
              <span>{t('আপনার জমি, স্ক্যান ও বাজারের চুক্তির রেকর্ড নাম ছাড়া থেকে যাবে, কারণ অন্য মানুষের চুক্তি ও অডিট রেকর্ড এগুলোর ওপর নির্ভর করে।', "Your land, scan and deal records stay without your name, because other people's deals and the audit record depend on them.")}</span>
              <span>{t('এই নম্বর দিয়ে আবার ঢুকতে চাইলে নতুন করে নিবন্ধন করতে হবে।', 'To use this number again you will need to register afresh.')}</span>
            </>
          ) : (
            <span>{t('আপনি সরকারের পক্ষে কাজ করেন, তাই আপনার অনুরোধ একজন প্রশাসক যাচাই করবেন। ততদিন অ্যাকাউন্ট চালু থাকবে।', 'You act for the government, so an administrator reviews your request. Your account stays active until then.')}</span>
          )}
        </div>
      </div>
      <div>
        <label className="lbl" htmlFor="del-reason">{t('কারণ (ঐচ্ছিক)', 'Reason (optional)')}</label>
        <input id="del-reason" className="input" maxLength={500} value={reason} onChange={(e) => setReason(e.target.value)} />
      </div>
      <div>
        <label className="lbl" htmlFor="del-confirm">{t(`নিশ্চিত করতে লিখুন: ${word}`, `To confirm, type: ${word}`)}</label>
        <input id="del-confirm" className="input" autoComplete="off" value={typed} onChange={(e) => setTyped(e.target.value)} />
      </div>
      {error && <div className="notice high" role="alert">{error}</div>}
      <div className="row">
        <button type="button" className="btn soft" disabled={busy} onClick={onClose}>{t('বাতিল', 'Cancel')}</button>
        <button type="button" className="btn danger grow" disabled={busy || typed.trim().toUpperCase() !== word.toUpperCase()} onClick={submit}>{busy ? '…' : t('স্থায়ীভাবে মুছে ফেলুন', 'Delete permanently')}</button>
      </div>
    </Sheet>
  )
}
