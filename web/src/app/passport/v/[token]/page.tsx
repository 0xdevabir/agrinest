'use client'

import { useParams } from 'next/navigation'
import { useCallback, useEffect, useState } from 'react'
import { Disclaimer, PassportBody, PassportStyles, PURPOSE, QrCode, SCOPE, ScoreCard } from '@/components/passport'
import { Segmented, Skeletons } from '@/components/ui'
import { useApp, type Lang } from '@/lib/app'
import type { PassportPublic, PassportVerifyResult } from '@/lib/types'

type Failure = { status: number; bn: string; en: string }

const TIMEOUT_MS = 15_000

/** Public, read-only, printable view of a farmer's shared Krishi Passport. No sign-in; the link is the key. */
export default function PublicPassportPage() {
  const { t, pick, num, lang, setLang } = useApp()
  const params = useParams<{ token: string }>()
  const token = String(params?.token ?? '')
  const [data, setData] = useState<PassportPublic | null>(null)
  const [fail, setFail] = useState<Failure | null>(null)
  const [check, setCheck] = useState<PassportVerifyResult | null>(null)
  const [checking, setChecking] = useState(false)
  const [href, setHref] = useState('')

  useEffect(() => { setHref(window.location.href.split('#')[0]) }, [])

  useEffect(() => {
    if (!/^[A-Za-z0-9]{32,128}$/.test(token)) {
      setFail({ status: 404, bn: 'এই লিংকটি সঠিক নয়।', en: 'This link is not valid.' })
      return
    }
    const abort = new AbortController()
    const timer = setTimeout(() => abort.abort(), TIMEOUT_MS)
    fetch(`/api/passport/v/${token}`, { headers: { Accept: 'application/json' }, cache: 'no-store', signal: abort.signal })
      .then(async (res) => {
        const body = await res.json().catch(() => null)
        if (res.ok) setData(body as PassportPublic)
        else setFail({ status: res.status, bn: body?.message ?? 'পাসপোর্টটি খোলা যায়নি।', en: body?.message_en ?? 'The passport could not be opened.' })
      })
      .catch(() => setFail({ status: 0, bn: 'সংযোগ নেই বা সার্ভার সাড়া দিচ্ছে না। আবার চেষ্টা করুন।', en: 'No connection, or the server did not answer. Try again.' }))
      .finally(() => clearTimeout(timer))
    return () => { clearTimeout(timer); abort.abort() }
  }, [token])

  const verify = useCallback(async () => {
    setChecking(true)
    try {
      const res = await fetch('/api/passport/verify', { method: 'POST', headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: JSON.stringify({ token }) })
      setCheck(await res.json())
    } catch {
      setCheck(null)
    } finally {
      setChecking(false)
    }
  }, [token])

  const date = (iso: string) => new Date(iso).toLocaleDateString(lang === 'bn' ? 'bn-BD' : 'en-GB', { day: 'numeric', month: 'long', year: 'numeric' })

  return (
    <main className="page wide">
      <PassportStyles />
      <div className="row no-print" style={{ justifyContent: 'space-between', flexWrap: 'wrap' }}>
        <b>AgriNest</b>
        <div className="row">
          <Segmented<Lang> value={lang} onChange={setLang} options={[{ id: 'bn', label: 'বাংলা' }, { id: 'en', label: 'English' }]} />
          {data && <button className="btn small soft" onClick={() => window.print()}>{t('প্রিন্ট', 'Print')}</button>}
        </div>
      </div>
      <h1 className="large-title">{t('কৃষি পাসপোর্ট', 'Krishi Passport')}</h1>

      {fail && (
        <div className={`notice ${fail.status === 410 ? 'warn' : 'high'}`} role="alert" style={{ marginTop: 12 }}>
          <span>{lang === 'bn' ? fail.bn : fail.en}{fail.status === 410 && <> {t('নতুন লিংকের জন্য কৃষকের সাথে যোগাযোগ করুন।', 'Ask the farmer for a new link.')}</>}</span>
        </div>
      )}
      {!data && !fail && <Skeletons n={4} />}

      {data && (
        <>
          <p className="sub">
            {data.passport.farmer.name} · {pick(PURPOSE[data.share.purpose])} · {pick(SCOPE[data.share.scope])} · {t('মেয়াদ', 'Valid until')} {date(data.share.expires_at)}
          </p>
          {data.passport.demo && <div className="notice info" style={{ marginTop: 8 }}>{t('এটি ডেমো অ্যাকাউন্টের রেকর্ড।', 'This record belongs to a demo account.')}</div>}
          <div className="pp-grid two">
            <div className="pp-col">
              <ScoreCard score={data.passport.score} />
              <PassportBody p={data.passport} />
            </div>
            <div className="pp-col">
              <section className="card stack">
                <h2 style={{ margin: 0 }}>{data.verification.verified ? t('যাচাই করা হয়েছে ✓', 'Verified ✓') : t('যাচাই হয়নি', 'Not verified')}</h2>
                <p className="small" style={{ margin: 0 }}>
                  {t(`AgriNest ${date(data.verification.signed_at)} তারিখে এই রেকর্ডে সই করেছে। কেউ একটি সংখ্যাও বদলালে নিচের হ্যাশ মিলবে না।`, `AgriNest signed this record on ${date(data.verification.signed_at)}. Changing any value breaks the hash below.`)}
                </p>
                <div>
                  <div className="sub small">SHA-256</div>
                  <div className="pp-hash">{data.verification.hash}</div>
                </div>
                <div className="sub small">{data.verification.algorithm}</div>
                <button className="btn small soft no-print" onClick={verify} disabled={checking}>{checking ? t('যাচাই হচ্ছে…', 'Checking…') : t('সার্ভারে আবার যাচাই করুন', 'Re-check with the server')}</button>
                {check && (
                  <div className={`notice ${check.valid ? 'info' : 'high'}`} role="status">
                    <span>{lang === 'bn' ? check.message : check.message_en}</span>
                  </div>
                )}
                <p className="sub small" style={{ margin: 0 }}>
                  {t('ব্যাংক/এমএফআই সিস্টেমের জন্য:', 'For bank or MFI systems:')} <code className="pp-hash">GET /api/passport/v/…/.json</code>, <code className="pp-hash">POST {data.verification.verify_url}</code>
                </p>
              </section>
              {href && (
                <section className="card stack" style={{ alignItems: 'center' }}>
                  <div className="pp-qr"><QrCode value={href} size={148} label={t('এই পাসপোর্টের QR কোড', 'QR code for this passport')} /></div>
                  <div className="sub small" style={{ textAlign: 'center' }}>{t('স্ক্যান করে এই পাসপোর্ট খুলুন', 'Scan to open this passport')}</div>
                </section>
              )}
              <Disclaimer text={data.disclaimer} />
              <p className="sub small">
                {t('কৃষকের সম্মতিতে শেয়ার করা। ফোন নম্বর ও গ্রাম দেখানো হয় না। এই পেজ খোলার তথ্য কৃষক দেখতে পান।', 'Shared with the farmer\'s consent. Phone number and village are not shown. The farmer can see that this page was opened.')}
                {' '}{t('সংস্করণ', 'Version')} {data.passport.version} · {t('তৈরি', 'Generated')} {date(data.passport.generated_at)} · {t('স্কোর', 'Score')} {num(data.passport.score.total)}
              </p>
            </div>
          </div>
        </>
      )}
    </main>
  )
}
