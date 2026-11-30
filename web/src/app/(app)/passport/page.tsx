'use client'

import Link from 'next/link'
import { useState } from 'react'
import { Disclaimer, PassportBody, PassportStyles, PURPOSE, QrCode, SCOPE, ScoreCard } from '@/components/passport'
import { Segmented, Skeletons } from '@/components/ui'
import { api } from '@/lib/api'
import { useApp, useData } from '@/lib/app'
import type { Localized, PassportMine, PassportPurpose, PassportScope, PassportShare } from '@/lib/types'

const STATE: Record<PassportShare['state'], Localized & { bg: string; fg: string }> = {
  active: { bn: 'চালু', en: 'Active', bg: 'var(--tint)', fg: 'var(--sage)' },
  expired: { bn: 'মেয়াদ শেষ', en: 'Expired', bg: 'var(--line)', fg: 'var(--ink-2)' },
  revoked: { bn: 'বাতিল', en: 'Revoked', bg: 'rgba(217, 68, 63, .12)', fg: 'var(--urgent)' },
}

const VIA: Record<string, Localized> = {
  page: { bn: 'পেজ খুলেছে', en: 'Opened the page' },
  api: { bn: 'সিস্টেম (API) পড়েছে', en: 'Read by a system (API)' },
  verify: { bn: 'যাচাই করেছে', en: 'Verified it' },
}

export default function PassportPage() {
  const { t, pick, num, user, lang } = useApp()
  const { data, error, reload } = useData<PassportMine>(user?.role === 'farmer' ? '/passport' : null)

  if (user && user.role !== 'farmer') {
    return (
      <div className="page">
        <h1 className="large-title">{t('কৃষি পাসপোর্ট', 'Krishi Passport')}</h1>
        <div className="notice info">{t('কৃষি পাসপোর্ট শুধু কৃষক নিজে দেখতে ও শেয়ার করতে পারেন।', 'Only the farmer can view and share their Krishi Passport.')}</div>
      </div>
    )
  }

  const at = (iso: string) => new Date(iso).toLocaleString(lang === 'bn' ? 'bn-BD' : 'en-GB', { day: 'numeric', month: 'short', hour: 'numeric', minute: '2-digit' })

  return (
    <div className="page wide">
      <PassportStyles />
      <Link href="/profile" className="sub small no-print">← {t('প্রোফাইল', 'Profile')}</Link>
      <h1 className="large-title">{t('কৃষি পাসপোর্ট', 'Krishi Passport')}</h1>
      <p className="sub">{t('আপনার যাচাইযোগ্য খামার রেকর্ড। আপনার সম্মতি ছাড়া কেউ দেখতে পারে না।', 'Your verifiable farm record. Nobody sees it without your consent.')}</p>

      {error && !data && <div className="notice high" role="alert">{error}</div>}
      {!data ? <Skeletons n={4} /> : (
        <div className="pp-grid two">
          <div className="pp-col">
            <ScoreCard score={data.passport.score} />
            <Disclaimer text={data.passport.disclaimer} />
            <PassportBody p={data.passport} />
          </div>
          <div className="pp-col">
            <ShareForm options={data.options} onCreated={reload} />
            <section className="card">
              <h2>{t('শেয়ার লিংক', 'Share links')}</h2>
              {data.shares.length === 0
                ? <p className="sub small">{t('এখনো কোনো লিংক নেই।', 'No links yet.')}</p>
                : data.shares.map((s) => <ShareRow key={s.id} share={s} onChange={reload} at={at} />)}
            </section>
            <section className="card">
              <h2>{t('কে দেখেছে', 'Who opened it')}</h2>
              {data.views.length === 0 ? <p className="sub small">{t('এখনো কেউ খোলেনি।', 'Nobody has opened a link yet.')}</p> : (
                <ul className="log">
                  {data.views.map((v) => (
                    <li key={v.id}>
                      <time dateTime={v.at}>{at(v.at)}</time>
                      <span className="grow" style={{ minWidth: 0 }}>
                        {pick(VIA[v.via])}{v.purpose && <> · {pick(PURPOSE[v.purpose])}</>}
                        <div className="sub small truncate">{v.agent ?? t('অজানা ব্রাউজার', 'Unknown browser')} · {t('দর্শক', 'viewer')} #{v.viewer}</div>
                      </span>
                    </li>
                  ))}
                </ul>
              )}
              <p className="sub small" style={{ margin: '8px 0 0' }}>{t('দর্শকের আইপি ঠিকানা রাখা হয় না, শুধু একটি গোপন কোড।', 'Viewer IP addresses are not stored, only a one-way code.')}</p>
            </section>
            <p className="sub small">{t('ফোন নম্বর ও গ্রাম কখনো শেয়ার হয় না।', 'Your phone number and village are never shared.')} {num(data.shares.filter((s) => s.state === 'active').length)}/{num(data.options.max_active)} {t('টি লিংক চালু', 'links active')}</p>
          </div>
        </div>
      )}
    </div>
  )
}

function ShareForm({ options, onCreated }: { options: PassportMine['options']; onCreated: () => void }) {
  const { t, pick, num, toast, lang } = useApp()
  const [purpose, setPurpose] = useState<PassportPurpose>('loan')
  const [days, setDays] = useState<string>(String(options.days[0] ?? 7))
  const [scope, setScope] = useState<PassportScope>('summary')
  const [consent, setConsent] = useState(false)
  const [busy, setBusy] = useState(false)
  const [err, setErr] = useState<string | null>(null)

  async function create() {
    setBusy(true)
    setErr(null)
    try {
      const res = await api<{ message: string; message_en: string }>('/passport/shares', { method: 'POST', body: { purpose, days: Number(days), scope, consent: true } })
      toast(lang === 'bn' ? res.message : res.message_en)
      setConsent(false)
      onCreated()
    } catch (e) {
      setErr((e as Error).message)
    } finally {
      setBusy(false)
    }
  }

  return (
    <section className="card stack no-print">
      <h2 style={{ margin: 0 }}>{t('নতুন শেয়ার লিংক', 'New share link')}</h2>
      <div>
        <label className="lbl">{t('কার জন্য', 'Purpose')}</label>
        <Segmented<PassportPurpose> value={purpose} onChange={setPurpose} options={options.purposes.map((p) => ({ id: p, label: pick(PURPOSE[p]) }))} />
      </div>
      <div>
        <label className="lbl">{t('মেয়াদ', 'Expires after')}</label>
        <Segmented<string> value={days} onChange={setDays} options={options.days.map((d) => ({ id: String(d), label: `${num(d)} ${t('দিন', 'days')}` }))} />
      </div>
      <div>
        <label className="lbl">{t('কী দেখাবে', 'What it shows')}</label>
        <Segmented<PassportScope> value={scope} onChange={setScope} options={options.scopes.map((s) => ({ id: s, label: pick(SCOPE[s]) }))} />
        <p className="sub small" style={{ margin: '6px 4px 0' }}>
          {scope === 'summary'
            ? t('শুধু জেলা ও উপজেলা দেখাবে, জমির সঠিক অবস্থান নয়।', 'Shows only district and upazila, not where your fields are.')
            : t('জমির ম্যাপ ও অবস্থানও দেখাবে (বিমা যাচাইয়ের জন্য)।', 'Also shows your field map and locations (for insurance checks).')}
        </p>
      </div>
      <label className="row small" style={{ alignItems: 'flex-start', cursor: 'pointer' }}>
        <input type="checkbox" checked={consent} onChange={(e) => setConsent(e.target.checked)} style={{ marginTop: 3, width: 18, height: 18, flex: 'none' }} />
        <span>
          {t(
            `আমি সম্মতি দিচ্ছি: এই লিংক যার কাছে থাকবে, সে ${num(Number(days))} দিন আমার খামার রেকর্ড (${pick(SCOPE[scope])}) দেখতে পারবে। আমি যেকোনো সময় বাতিল করতে পারি। আমার ফোন নম্বর শেয়ার হবে না।`,
            `I consent: whoever has this link can see my farm record (${pick(SCOPE[scope])}) for ${days} days. I can revoke it at any time. My phone number is not shared.`,
          )}
        </span>
      </label>
      {err && <div className="notice high" role="alert">{err}</div>}
      <button className="btn block" disabled={!consent || busy} onClick={create}>{busy ? t('তৈরি হচ্ছে…', 'Creating…') : t('লিংক তৈরি করুন', 'Create link')}</button>
    </section>
  )
}

function ShareRow({ share: s, onChange, at }: { share: PassportShare; onChange: () => void; at: (iso: string) => string }) {
  const { t, pick, num, toast, lang } = useApp()
  const [showQr, setShowQr] = useState(false)
  const [busy, setBusy] = useState(false)
  const url = s.path && typeof window !== 'undefined' ? `${window.location.origin}${s.path}` : null
  const st = STATE[s.state]

  async function copy() {
    if (!url) return
    try {
      await navigator.clipboard.writeText(url)
      toast(t('লিংক কপি হয়েছে', 'Link copied'))
    } catch {
      toast(t('কপি করা যায়নি, লিংকটি নিজে কপি করুন', 'Could not copy; copy the link by hand'))
    }
  }

  async function revoke() {
    if (!window.confirm(t('এই লিংক বাতিল করবেন? এরপর কেউ এটি খুলতে পারবে না।', 'Revoke this link? Nobody will be able to open it after this.'))) return
    setBusy(true)
    try {
      const res = await api<{ message: string; message_en: string }>(`/passport/shares/${s.id}/revoke`, { method: 'POST' })
      toast(lang === 'bn' ? res.message : res.message_en)
      onChange()
    } catch (e) {
      toast((e as Error).message)
    } finally {
      setBusy(false)
    }
  }

  return (
    <div className="pp-share">
      <div className="row" style={{ justifyContent: 'space-between' }}>
        <b style={{ fontWeight: 600 }}>{pick(PURPOSE[s.purpose])} · {pick(SCOPE[s.scope])}</b>
        <span className="pill" style={{ background: st.bg, color: st.fg }}>{pick(st)}</span>
      </div>
      <div className="sub small">
        {t('স্কোর', 'Score')} {num(s.score)} · {s.state === 'revoked' && s.revoked_at ? `${t('বাতিল', 'Revoked')} ${at(s.revoked_at)}` : `${t('মেয়াদ', 'Expires')} ${at(s.expires_at)}`} · {num(s.view_count)} {t('বার দেখা', s.view_count === 1 ? 'view' : 'views')}
      </div>
      {s.state === 'active' && url && (
        <>
          <div className="pp-hash">{url}</div>
          <div className="pp-wrap no-print">
            <button className="btn small soft" onClick={copy}>{t('লিংক কপি', 'Copy link')}</button>
            <button className="btn small soft" onClick={() => setShowQr((v) => !v)} aria-expanded={showQr}>{showQr ? t('QR লুকান', 'Hide QR') : t('QR কোড', 'QR code')}</button>
            <a className="btn small soft" href={s.path ?? '#'} target="_blank" rel="noopener noreferrer">{t('খুলুন', 'Open')}</a>
            <button className="btn small danger" onClick={revoke} disabled={busy}>{t('বাতিল করুন', 'Revoke')}</button>
          </div>
          {showQr && <div className="pp-qr"><QrCode value={url} label={t('পাসপোর্ট লিংকের QR কোড', 'QR code for the passport link')} /></div>}
        </>
      )}
      <div className="pp-hash">SHA-256 {s.snapshot_hash.slice(0, 16)}…</div>
    </div>
  )
}
