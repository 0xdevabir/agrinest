'use client'

import Link from 'next/link'
import { useParams } from 'next/navigation'
import { useState } from 'react'
import { EVENT_EMOJI } from '@/components/disaster'
import { Tile } from '@/components/national'
import { CachedBadge } from '@/components/network'
import { Empty, Skeletons, dateLabel, kg } from '@/components/ui'
import { api } from '@/lib/api'
import { useApp, useData } from '@/lib/app'
import { downloadCsv, openReport, taka } from '@/lib/disaster'
import type { DisasterEvent, DisasterMeta, DisasterSummary } from '@/lib/types'

export default function DisasterDetailPage() {
  const { id } = useParams<{ id: string }>()
  const { t, num, lang, user, toast } = useApp()
  const { data, error, cachedAt, reload } = useData<DisasterMeta & { event: DisasterEvent }>(`/disasters/${id}`)
  const manager = user?.role === 'officer' || user?.role === 'admin'
  const { data: sum, reload: reloadSum } = useData<{ summary: DisasterSummary }>(manager && data?.event.status !== 'suggested' ? `/disasters/${id}/summary` : null)
  const [busy, setBusy] = useState('')

  if (!data) {
    return <div className="page wide">{error ? <div className="notice high" role="alert">{error}</div> : <Skeletons n={4} />}</div>
  }
  const e = data.event
  const s = sum?.summary

  const run = async (key: string, fn: () => Promise<unknown>) => {
    setBusy(key)
    try { await fn() } catch (err) { toast((err as Error).message) } finally { setBusy('') }
  }
  const close = () => run('close', async () => {
    if (!window.confirm(t('দুর্যোগটি বন্ধ করবেন? এরপর নতুন রিপোর্ট নেওয়া হবে না।', 'Close this disaster? No new reports will be taken.'))) return
    await api(`/disasters/${e.id}/close`, { method: 'POST' })
    toast(t('বন্ধ করা হয়েছে', 'Closed'))
    reload()
    reloadSum()
  })
  const activate = () => run('activate', async () => {
    await api(`/disasters/${e.id}/activate`, { method: 'POST' })
    toast(t('দুর্যোগ ঘোষণা হয়েছে; এলাকার কৃষকদের জানানো হচ্ছে', 'Declared; farmers in the area are being told'))
    reload()
    reloadSum()
  })

  return (
    <div className="page wide">
      <Link href="/disaster" className="sub">‹ {t('দুর্যোগ সুরক্ষা', 'Disaster Shield')}</Link>
      <div className="ds-head" style={{ marginTop: 8 }}>
        <span className="ds-emoji" aria-hidden style={{ fontSize: 44 }}>{EVENT_EMOJI[e.type]}</span>
        <div className="grow" style={{ minWidth: 0 }}>
          <h1 className="large-title" style={{ fontSize: 26 }}>{e.name}</h1>
          <div className="ds-meta">
            <span className="ds-tag">{t(e.type_label.bn, e.type_label.en)}</span>
            <span>{e.status === 'active' ? t('চলমান', 'Active') : e.status === 'suggested' ? t('প্রস্তাবিত', 'Suggested') : t('শেষ', 'Closed')}</span>
            <span>{dateLabel(e.starts_on, lang)}{e.ends_on ? ` – ${dateLabel(e.ends_on, lang)}` : ''}</span>
            {e.is_demo && <span className="ds-tag">{t('ডেমো', 'Demo')}</span>}
          </div>
        </div>
      </div>
      <CachedBadge cachedAt={cachedAt} />
      <p className="sub" style={{ marginTop: 8 }}>{t('এলাকা', 'Area')}: {e.districts.join(', ')}{e.upazilas.length ? ` · ${e.upazilas.join(', ')}` : ` (${t('পুরো জেলা', 'whole district')})`}</p>
      {e.note && <p className="notice info" style={{ marginTop: 10 }}>{e.note}</p>}

      {e.my_fields.length > 0 && (
        <section>
          <h2 className="section-title">{t('আপনার জমি', 'Your land')}</h2>
          <div className="group">
            {e.my_fields.map((f) => (
              <div key={f.id} className="cell">
                <span className="grow"><b>{f.name}</b>{f.farmer && <span className="sub small"> · {f.farmer}</span>}</span>
                {f.report_id
                  ? <span className="flag ok">✓ {t('রিপোর্ট পাঠানো হয়েছে', 'Report sent')}</span>
                  : e.accepts_reports && <Link className="btn small" href={`/disaster/${e.id}/report?field=${f.id}`}>{t('রিপোর্ট করুন', 'Report')}</Link>}
              </div>
            ))}
          </div>
        </section>
      )}

      <div className="tiles four">
        <Tile label={t('ক্ষতির রিপোর্ট', 'Damage reports')} value={num(e.stats.reports)} />
        <Tile label={t('যাচাই বাকি', 'Waiting for check')} value={num(e.stats.pending)} />
        <Tile label={t('যাচাইকৃত ক্ষতি', 'Verified loss')} value={kg(e.stats.verified_loss_kg, num, t)} />
        <Tile label={t('যাচাইকৃত মূল্য', 'Verified value')} value={taka(e.stats.verified_loss_bdt, num, t)} />
      </div>

      {manager && (
        <div className="ds-actions" style={{ marginTop: 14 }}>
          {e.status === 'suggested' && e.can_manage && <button className="btn" disabled={!!busy} onClick={activate}>{t('নিশ্চিত করে ঘোষণা করুন', 'Confirm and declare')}</button>}
          {user?.role === 'officer' && e.status !== 'suggested' && <Link className="btn" href={`/disaster/queue?event=${e.id}`}>{t('যাচাইয়ের তালিকা', 'Verify queue')}</Link>}
          {e.status !== 'suggested' && (
            <>
              <button className="btn soft" disabled={!!busy} onClick={() => run('report', () => openReport(e.id))}>🖨️ {t('প্রতিবেদন (প্রিন্ট)', 'Printable report')}</button>
              <button className="btn soft" disabled={!!busy} onClick={() => run('csv', () => downloadCsv(e.id, false))}>⬇️ {t('সারাংশ CSV', 'Summary CSV')}</button>
              {user?.role === 'officer' && <button className="btn soft" disabled={!!busy} onClick={() => run('csv', () => downloadCsv(e.id, true))}>⬇️ {t('কৃষকভিত্তিক CSV', 'Per-farmer CSV')}</button>}
            </>
          )}
          {e.status !== 'closed' && e.can_manage && <button className="btn danger" disabled={!!busy} onClick={close}>{t('দুর্যোগ বন্ধ করুন', 'Close disaster')}</button>}
        </div>
      )}
      {manager && e.status !== 'suggested' && <p className="sub small" style={{ marginTop: 8 }}>{t('প্রতিটি রপ্তানি অডিট লগে লেখা হয় এবং অডিট চেইনের হ্যাশ বহন করে।', 'Every export is written to the audit log and carries the audit chain hash.')}</p>}

      {manager && e.status !== 'suggested' && (
        <section>
          <h2 className="section-title">{t('জেলা ও উপজেলাভিত্তিক সারাংশ', 'Summary by district and upazila')}{s?.scope && s.scope !== 'national' ? ` · ${s.scope}` : ''}</h2>
          {!s ? <Skeletons n={2} /> : s.districts.length === 0 ? <Empty icon="📋">{t('এখনো কোনো রিপোর্ট নেই।', 'No reports yet.')}</Empty> : (
            <>
              <div className="card table-wrap">
                <table>
                  <thead>
                    <tr>
                      <th>{t('জেলা / উপজেলা', 'District / upazila')}</th>
                      <th>{t('কৃষক', 'Farmers')}</th>
                      <th>{t('রিপোর্ট', 'Reports')}</th>
                      <th>{t('যাচাই বাকি', 'Waiting')}</th>
                      <th>{t('হেক্টর', 'Hectares')}</th>
                      <th>{t('যাচাইকৃত টন', 'Verified t')}</th>
                      <th>{t('যাচাইকৃত টাকা', 'Verified ৳')}</th>
                    </tr>
                  </thead>
                  <tbody>
                    {s.districts.flatMap((d) => [
                      <tr key={d.district}>
                        <th>{d.district}</th>
                        <td>{num(d.farmers)}</td><td>{num(d.reports)}</td><td>{num(d.pending)}</td>
                        <td>{num(d.hectares)}</td><td>{num(d.verified_loss_tonnes)}</td><td>{taka(d.verified_loss_bdt, num, t)}</td>
                      </tr>,
                      ...d.upazilas.map((u) => (
                        <tr key={`${d.district}|${u.upazila}`}>
                          <td style={{ paddingLeft: 28 }}>{u.upazila}<span className="sub small"> · {u.crops.map((c) => t(c.bn, c.en)).join(', ')}</span></td>
                          <td>{num(u.farmers)}</td><td>{num(u.reports)}</td><td>{num(u.pending)}</td>
                          <td>{num(u.hectares)}</td><td>{num(u.verified_loss_tonnes)}</td><td>{taka(u.verified_loss_bdt, num, t)}</td>
                        </tr>
                      )),
                    ])}
                    <tr>
                      <th>{t('মোট', 'Total')}</th>
                      <td><b>{num(s.totals.farmers)}</b></td><td><b>{num(s.totals.reports)}</b></td><td><b>{num(s.totals.pending)}</b></td>
                      <td><b>{num(s.totals.hectares)}</b></td><td><b>{num(s.totals.verified_loss_tonnes)}</b></td><td><b>{taka(s.totals.verified_loss_bdt, num, t)}</b></td>
                    </tr>
                  </tbody>
                </table>
              </div>

              <h2 className="section-title">{t('ফসলভিত্তিক', 'By crop')}</h2>
              <div className="card table-wrap">
                <table>
                  <thead>
                    <tr>
                      <th>{t('ফসল', 'Crop')}</th>
                      <th>{t('রিপোর্ট', 'Reports')}</th>
                      <th>{t('হেক্টর', 'Hectares')}</th>
                      <th>{t('দাবিকৃত ক্ষতি', 'Claimed loss')}</th>
                      <th>{t('যাচাইকৃত টন', 'Verified t')}</th>
                      <th>{t('যাচাইকৃত টাকা', 'Verified ৳')}</th>
                    </tr>
                  </thead>
                  <tbody>
                    {s.crops.map((c) => (
                      <tr key={c.crop}>
                        <th>{t(c.bn, c.en)}</th>
                        <td>{num(c.reports)}</td><td>{num(c.hectares)}</td><td>{kg(c.claimed_loss_kg, num, t)}</td>
                        <td>{num(c.verified_loss_tonnes)}</td><td>{taka(c.verified_loss_bdt, num, t)}</td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
              <p className="sub small" style={{ marginTop: 8 }}>{t('সারাংশ উপজেলা পর্যন্ত; কোনো কৃষকের নাম বা ফোন নেই। বাতিল রিপোর্ট মোটে ধরা হয়নি।', 'Totals stop at upazila level; no farmer names or phones. Rejected reports are not counted.')}</p>
            </>
          )}
        </section>
      )}
    </div>
  )
}
