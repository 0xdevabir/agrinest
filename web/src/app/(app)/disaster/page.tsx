'use client'

import Link from 'next/link'
import { useState } from 'react'
import { EVENT_EMOJI } from '@/components/disaster'
import { CachedBadge } from '@/components/network'
import { Empty, Segmented, Skeletons, dateLabel } from '@/components/ui'
import { api } from '@/lib/api'
import { useApp, useData } from '@/lib/app'
import { taka } from '@/lib/disaster'
import type { DisasterEvent, DisasterList, DisasterType } from '@/lib/types'

type Filter = 'active' | 'suggested' | 'closed'

export default function DisasterPage() {
  const { t, user } = useApp()
  const [filter, setFilter] = useState<Filter>('active')
  const { data, error, cachedAt, reload } = useData<DisasterList>(`/disasters?status=${filter}`)
  const [declaring, setDeclaring] = useState(false)
  const manager = user?.role === 'officer' || user?.role === 'admin'

  return (
    <div className="page wide">
      <div className="row" style={{ justifyContent: 'space-between', alignItems: 'center' }}>
        <h1 className="large-title">🛡️ {t('দুর্যোগ সুরক্ষা', 'Disaster Shield')}</h1>
        {user?.role === 'officer' && <Link href="/disaster/queue" className="btn soft small">{t('যাচাইয়ের তালিকা', 'Verify queue')} →</Link>}
      </div>
      <p className="sub">{t('বন্যা, ঝড়, শিলাবৃষ্টি বা খরায় ফসলের ক্ষতির রিপোর্ট ও যাচাই', 'Report and verify crop damage from floods, storms, hail or drought')}</p>
      <CachedBadge cachedAt={cachedAt} />

      <div className="row" style={{ marginTop: 14, gap: 10, flexWrap: 'wrap' }}>
        <div style={{ maxWidth: 420, flex: '1 1 280px' }}>
          <Segmented
            value={filter}
            onChange={setFilter}
            options={[
              { id: 'active', label: t('চলমান', 'Active') },
              ...(manager ? [{ id: 'suggested' as const, label: t('প্রস্তাবিত', 'Suggested') }] : []),
              { id: 'closed', label: t('শেষ', 'Closed') },
            ]}
          />
        </div>
        {data?.can_declare && !declaring && <button className="btn small" onClick={() => setDeclaring(true)}>+ {t('দুর্যোগ ঘোষণা', 'Declare disaster')}</button>}
      </div>

      {declaring && data && <DeclareForm types={data.types} onDone={() => { setDeclaring(false); setFilter('active'); reload() }} onCancel={() => setDeclaring(false)} />}

      {filter === 'suggested' && <p className="notice info" style={{ marginTop: 12 }}>{t('আবহাওয়ার ঝুঁকি থেকে স্বয়ংক্রিয় প্রস্তাব। আপনি নিশ্চিত না করা পর্যন্ত কৃষককে জানানো হয় না।', 'Suggested automatically from weather risk. Farmers are not told until you confirm.')}</p>}

      <div className="ds-events">
        {!data && !error && <Skeletons n={3} />}
        {error && !data && <div className="notice high" role="alert">{error}</div>}
        {data && data.events.length === 0 && <Empty icon="🛡️">{t('এখানে কোনো দুর্যোগ নেই।', 'No disasters here.')}</Empty>}
        {data?.events.map((e) => <EventRow key={e.id} event={e} onChanged={reload} />)}
      </div>
    </div>
  )
}

function EventRow({ event: e, onChanged }: { event: DisasterEvent; onChanged: () => void }) {
  const { t, num, lang, toast } = useApp()
  const [busy, setBusy] = useState(false)
  const open = e.my_fields.filter((f) => !f.report_id)

  const activate = async () => {
    setBusy(true)
    try {
      await api(`/disasters/${e.id}/activate`, { method: 'POST' })
      toast(t('দুর্যোগ ঘোষণা হয়েছে; এলাকার কৃষকদের জানানো হচ্ছে', 'Declared; farmers in the area are being told'))
      onChanged()
    } catch (err) {
      toast((err as Error).message)
    } finally {
      setBusy(false)
    }
  }

  return (
    <div className="ds-report">
      <Link href={`/disaster/${e.id}`} className="ds-head" style={{ color: 'inherit', textDecoration: 'none' }}>
        <span className="ds-emoji" aria-hidden>{EVENT_EMOJI[e.type]}</span>
        <span className="grow" style={{ minWidth: 0 }}>
          <b>{e.name}</b>
          <span className="ds-meta">
            <span className="ds-tag">{t(e.type_label.bn, e.type_label.en)}</span>
            <span>{e.districts.join(', ')}{e.upazilas.length ? ` · ${e.upazilas.join(', ')}` : ''}</span>
            <span>{dateLabel(e.starts_on, lang)}{e.ends_on ? ` – ${dateLabel(e.ends_on, lang)}` : ''}</span>
            {e.is_demo && <span className="ds-tag">{t('ডেমো', 'Demo')}</span>}
          </span>
        </span>
        <span aria-hidden>›</span>
      </Link>
      {e.status !== 'suggested' && (
        <div className="ds-meta">
          <span>{t(`${num(e.stats.reports)}টি রিপোর্ট`, `${num(e.stats.reports)} reports`)}</span>
          <span>{t(`${num(e.stats.pending)}টি যাচাই বাকি`, `${num(e.stats.pending)} waiting`)}</span>
          <span>{t('যাচাইকৃত ক্ষতি', 'Verified loss')}: {taka(e.stats.verified_loss_bdt, num, t)}</span>
        </div>
      )}
      {e.accepts_reports && open.length > 0 && (
        <Link href={`/disaster/${e.id}/report${open.length === 1 ? `?field=${open[0].id}` : ''}`} className="btn block">
          {t('ক্ষতি হলে ২ মিনিটে রিপোর্ট করুন', 'Report damage in 2 minutes')}
        </Link>
      )}
      {e.my_fields.some((f) => f.report_id) && <p className="sub small">✓ {t(`${num(e.my_fields.filter((f) => f.report_id).length)}টি জমির রিপোর্ট পাঠানো হয়েছে`, `${num(e.my_fields.filter((f) => f.report_id).length)} land report(s) sent`)}</p>}
      {e.status === 'suggested' && e.can_manage && (
        <button className="btn block" disabled={busy} onClick={activate}>{busy ? t('অপেক্ষা করুন…', 'Please wait…') : t('নিশ্চিত করে ঘোষণা করুন', 'Confirm and declare')}</button>
      )}
    </div>
  )
}

function DeclareForm({ types, onDone, onCancel }: { types: DisasterList['types']; onDone: () => void; onCancel: () => void }) {
  const { t, user, toast } = useApp()
  const today = new Date().toISOString().slice(0, 10)
  const [type, setType] = useState<DisasterType>('flood')
  const [name, setName] = useState('')
  const [districts, setDistricts] = useState(user?.role === 'officer' ? user.district ?? '' : '')
  const [upazilas, setUpazilas] = useState('')
  const [startsOn, setStartsOn] = useState(today)
  const [endsOn, setEndsOn] = useState('')
  const [note, setNote] = useState('')
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')

  const split = (s: string) => s.split(/[,،]/).map((x) => x.trim()).filter(Boolean)

  const submit = async () => {
    setBusy(true)
    setError('')
    try {
      await api('/disasters', { body: { type, name: name.trim(), districts: split(districts), upazilas: split(upazilas), starts_on: startsOn, ends_on: endsOn || null, note: note.trim() || null } })
      toast(t('দুর্যোগ ঘোষণা হয়েছে; এলাকার কৃষকদের জানানো হচ্ছে', 'Declared; farmers in the area are being told'))
      onDone()
    } catch (e) {
      setError((e as Error).message)
    } finally {
      setBusy(false)
    }
  }

  return (
    <div className="card ds-form" style={{ marginTop: 14 }}>
      <h2>{t('নতুন দুর্যোগ ঘোষণা', 'Declare a disaster')}</h2>
      <div className="chips" role="radiogroup" aria-label={t('দুর্যোগের ধরন', 'Disaster type')}>
        {(Object.keys(types) as DisasterType[]).map((k) => (
          <button key={k} type="button" role="radio" aria-checked={type === k} className={`chip${type === k ? ' on' : ''}`} onClick={() => setType(k)}>
            {EVENT_EMOJI[k]} {t(types[k].bn, types[k].en)}
          </button>
        ))}
      </div>
      <label>{t('নাম', 'Name')}<input className="input" value={name} maxLength={120} onChange={(e) => setName(e.target.value)} placeholder={t('যেমন: সুনামগঞ্জ আকস্মিক বন্যা', 'e.g. Sunamganj flash flood')} /></label>
      <label>{t('জেলা (কমা দিয়ে আলাদা)', 'Districts (comma separated)')}<input className="input" value={districts} onChange={(e) => setDistricts(e.target.value)} readOnly={user?.role === 'officer'} /></label>
      <label>{t('উপজেলা (ঐচ্ছিক; খালি রাখলে পুরো জেলা)', 'Upazilas (optional; empty means the whole district)')}<input className="input" value={upazilas} onChange={(e) => setUpazilas(e.target.value)} /></label>
      <div className="row" style={{ gap: 10 }}>
        <label className="grow">{t('শুরু', 'Starts')}<input className="input" type="date" value={startsOn} onChange={(e) => setStartsOn(e.target.value)} /></label>
        <label className="grow">{t('শেষ (ঐচ্ছিক)', 'Ends (optional)')}<input className="input" type="date" value={endsOn} min={startsOn} onChange={(e) => setEndsOn(e.target.value)} /></label>
      </div>
      <label>{t('নোট', 'Note')}<textarea className="input" rows={2} maxLength={1000} value={note} onChange={(e) => setNote(e.target.value)} /></label>
      <p className="sub small">{t('ঘোষণার পর এলাকার কৃষকদের অ্যাপে ও (সম্মতি থাকলে) এসএমএসে জানানো হবে।', 'After declaring, farmers in the area are told in the app and by SMS (if they agreed).')}</p>
      {error && <div className="notice high" role="alert">{error}</div>}
      <div className="ds-actions">
        <button className="btn soft" onClick={onCancel}>{t('বাতিল', 'Cancel')}</button>
        <button className="btn" disabled={busy || !name.trim() || !split(districts).length || !startsOn} onClick={submit}>{busy ? t('অপেক্ষা করুন…', 'Please wait…') : t('ঘোষণা করুন', 'Declare')}</button>
      </div>
    </div>
  )
}
