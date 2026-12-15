'use client'

import Link from 'next/link'
import { useEffect, useMemo, useRef, useState } from 'react'
import { api } from '@/lib/api'
import { useApp, useData } from '@/lib/app'
import { HEALTH, type Claim, type Field, type Health, type Localized, type OutbreakList } from '@/lib/types'
import { OutbreakToggle } from './OutbreakLayer'
import { OutbreakBanner } from './OutbreakPanel'
import { FarmerForm } from './actions'
import { AlertBell } from './alerts'
import { MapStage, addLandSteps, type StageHandle } from './MapStage'
import { TabGlyph } from './tab-icons'
import { CropPicture, Mark, type MarkName } from './picture'
import { CachedBadge } from './network'
import { DisasterBanner } from './disaster'
import { Sheet, StepBar, kg, area as areaText } from './ui'

/** Floats under the HUD when the map data came from the offline cache. */
const HudCached = ({ cachedAt }: { cachedAt: string | null }) => (cachedAt ? <div className="hud-cached"><CachedBadge cachedAt={cachedAt} /></div> : null)

type Level = { level: number; xp: number; floor: number; next: number; pct: number }
type Quest = Localized & { id: string; type: 'add_land' | 'guidance' | 'plant' | 'harvest' | 'scan'; points: number; field_id: number | null; urgent?: boolean }
type FarmAlert = Localized & { code: string; level: string; field_id: number; field_name: string }
type FarmData = {
  level: Level
  quests: Quest[]
  fields: Field[]
  alerts: FarmAlert[]
  totals: { acres: number; growing: number; expected_kg: number }
  /** Agents asking to manage this farmer, pending only. */
  claims?: Claim[]
}

const QUEST_ICON: Record<Quest['type'], MarkName> = { add_land: 'pin', guidance: 'officer', plant: 'seedling', harvest: 'harvest', scan: 'camera' }

// Alerts come fresh from the weather, so a hidden one only stays hidden for the day.
const HIDDEN_ALERTS = 'agrinest.alerts.hidden'
const alertKey = (a: FarmAlert) => `${a.field_id}:${a.code}`

function readHiddenAlerts(): string[] {
  try {
    const s = JSON.parse(localStorage.getItem(HIDDEN_ALERTS) ?? 'null')
    return s?.day === new Date().toDateString() && Array.isArray(s.keys) ? s.keys : []
  } catch { return [] }
}

function LandsSheet({ fields, onClose, onOpen, onRoute, onEdit, onAdd, onChange }: { fields: Field[]; onClose: () => void; onOpen: (id: number) => void; onRoute: (id: number) => void; onEdit: (id: number) => void; onAdd: () => void; onChange: () => void | Promise<void> }) {
  const { t, pick, num, toast } = useApp()

  const remove = async (f: Field) => {
    if (!window.confirm(t(`"${f.name}" মুছে ফেলবেন? সব তথ্য মুছে যাবে।`, `Delete "${f.name}" and all its records?`))) return
    try {
      await api(`/fields/${f.id}`, { method: 'DELETE' })
      await onChange()
    } catch (e) { toast((e as Error).message) }
  }

  return (
    <Sheet overMap title={t('আমার জমি', 'My lands')} subtitle={`${num(fields.length)} ${t('টি জমি', 'lands')}`} onClose={onClose}>
      <button className="btn block" onClick={onAdd}>➕ {t('নতুন জমি যোগ করুন', 'Add new land')}</button>
      {fields.length > 0 && (
        <div className="group">
          {fields.map((f) => (
            <div className="cell" key={f.id} style={{ padding: 0 }}>
              <button className="cell grow" style={{ minWidth: 0 }} onClick={() => onOpen(f.id)}>
                <span className="icon-tile" aria-hidden>{f.cycle ? <CropPicture crop={f.cycle.crop} /> : <Mark name="pin" />}</span>
                <span className="grow" style={{ minWidth: 0 }}>
                  <b className="truncate" style={{ display: 'block' }}>{f.name}</b>
                  <span className="sub small truncate" style={{ display: 'block' }}>{f.cycle ? pick(f.cycle) : t('ফসল নেই', 'No crop')} · {areaText(f.area_acres, num, t)}</span>
                </span>
              </button>
              <button className="close" style={{ marginRight: 8, flex: 'none' }} aria-label={`${t('যাওয়ার পথ', 'Directions')}: ${f.name}`} title={t('যাওয়ার পথ', 'Directions')} onClick={() => onRoute(f.id)}>🧭</button>
              <button className="close" style={{ marginRight: 8, flex: 'none' }} aria-label={`${t('সম্পাদনা', 'Edit')}: ${f.name}`} onClick={() => onEdit(f.id)}>✏️</button>
              <button className="close" style={{ marginRight: 12, flex: 'none' }} aria-label={`${t('মুছুন', 'Delete')}: ${f.name}`} onClick={() => remove(f)}>🗑️</button>
            </div>
          ))}
        </div>
      )}
    </Sheet>
  )
}

export function FarmHome() {
  const { t, pick, num, user, refreshUser } = useApp()
  const { data, cachedAt, reload } = useData<FarmData>('/dashboard/farm')
  const stage = useRef<StageHandle>(null)
  const [drawing, setDrawing] = useState(false)
  const [managing, setManaging] = useState(false)
  const [hiddenAlerts, setHiddenAlerts] = useState<string[]>([])

  useEffect(() => { setHiddenAlerts(readHiddenAlerts()) }, [])

  const hideAlert = (a: FarmAlert) => {
    const keys = [...hiddenAlerts, alertKey(a)]
    setHiddenAlerts(keys)
    try { localStorage.setItem(HIDDEN_ALERTS, JSON.stringify({ day: new Date().toDateString(), keys })) } catch { /* not persisted */ }
  }
  const changed = async () => { await reload(); refreshUser().catch(() => undefined) }
  const start = (q: Quest) => {
    if (q.type === 'add_land') setDrawing(true)
    else if (q.field_id) stage.current?.open(q.field_id, q.type === 'plant' || q.type === 'scan' || q.type === 'harvest' ? q.type : undefined)
  }
  const fields = data?.fields ?? []
  const alert = data?.alerts.find((a) => !hiddenAlerts.includes(alertKey(a)))

  return (
    <MapStage ref={stage} fields={fields} onChange={changed} drawing={drawing} onDrawingChange={setDrawing}>
      <div className="hud-top"><HudCached cachedAt={cachedAt} />
        <div className="glass hud-pill grow">
          <div className="row between">
            <b className="truncate">{user?.name}</b>
            {data && <span className="xp">{t('লেভেল', 'Level')} {num(data.level.level)}</span>}
          </div>
          <div className="progress" style={{ height: 6, margin: '6px 0 4px' }} role="progressbar" aria-valuenow={data?.level.pct ?? 0} aria-valuemin={0} aria-valuemax={100} aria-label="XP"><i style={{ width: `${data?.level.pct ?? 0}%`, background: '#5f7a57' }} /></div>
          {data && <div className="sub small truncate">{areaText(data.totals.acres, num, t)} · {num(data.totals.growing)} {t('ফসল চলছে', 'growing')} · ~{kg(data.totals.expected_kg, num, t)}</div>}
        </div>
        <AlertBell />
      </div>

      <div className="fab">
        <button className="btn lands-btn" onClick={() => setManaging(true)}>
          <span className="tab-ico" aria-hidden><TabGlyph name="field" /></span>{t('আমার জমি', 'My lands')}
          {data && <span className="lands-count">{num(fields.length)}</span>}
        </button>
        <Link href="/assistant" className="btn lands-btn" aria-label={t('কৃষি বন্ধুকে প্রশ্ন করুন', 'Ask Krishi Bondhu')}>
          <span aria-hidden>🎙️</span>{t('কৃষি বন্ধু', 'Krishi Bondhu')}
        </Link>
        <button className="round glass" aria-label={t('সব জমি দেখুন', 'Show all land')} onClick={() => stage.current?.fitAll()}>🎯</button>
      </div>

      {managing && (
        <LandsSheet
          fields={fields}
          onClose={() => setManaging(false)}
          onOpen={(id) => { setManaging(false); stage.current?.open(id) }}
          onRoute={(id) => { setManaging(false); stage.current?.route(id) }}
          onEdit={(id) => { setManaging(false); stage.current?.open(id, 'edit-land') }}
          onAdd={() => { setManaging(false); setDrawing(true) }}
          onChange={changed}
        />
      )}

      <div className="hud-bottom">
        {data?.claims?.[0] && <ClaimCard claim={data.claims[0]} more={data.claims.length - 1} onDone={reload} />}
        <OutbreakBanner onScan={(id) => stage.current?.open(id, 'scan')} />
        <DisasterBanner />
        {alert && (
          <div className={`notice map-alert ${alert.level === 'high' ? 'high' : 'warn'}`} role="status">
            <button className="map-alert-open" onClick={() => { hideAlert(alert); stage.current?.open(alert.field_id) }}>
              <span aria-hidden><Mark name="storm" frame="inline" /></span><span><b>{alert.field_name}:</b> {pick(alert)}</span>
            </button>
            <button className="close" aria-label={t('বিজ্ঞপ্তি লুকান', 'Hide notification')} onClick={() => hideAlert(alert)}>✕</button>
          </div>
        )}
        <div className="quests">
          {(data?.quests ?? []).map((q) => (
            <button key={q.id} className="quest glass" onClick={() => start(q)}>
              <span className="icon-tile" aria-hidden>{q.urgent ? <Mark name="alert" /> : <Mark name={QUEST_ICON[q.type]} />}</span>
              <span className="grow" style={{ fontWeight: 600, fontSize: 15 }}>{pick(q)}</span>
              <span className="xp">+{num(q.points)}</span>
            </button>
          ))}
          {data && !data.quests.length && (
            <div className="quest glass" style={{ cursor: 'default' }}><span className="icon-tile" aria-hidden><Mark name="done" /></span><span style={{ fontWeight: 600 }}>{t('আজকের সব কাজ শেষ!', 'All done for today!')}</span></div>
          )}
        </div>
      </div>
    </MapStage>
  )
}

/**
 * An agent asked to manage this farmer's land. The farmer decides; nothing is shared until they approve.
 */
function ClaimCard({ claim, more, onDone }: { claim: Claim; more: number; onDone: () => void | Promise<void> }) {
  const { t, num, toast } = useApp()
  const [busy, setBusy] = useState<'approve' | 'decline' | null>(null)
  const decide = async (action: 'approve' | 'decline') => {
    if (action === 'decline' && !window.confirm(t(`${claim.agent.name}-এর অনুরোধ বাতিল করবেন?`, `Decline ${claim.agent.name}'s request?`))) return
    setBusy(action)
    try {
      await api(`/claims/${claim.id}/${action}`, { method: 'POST' })
      toast(action === 'approve' ? `✅ ${t('অনুমোদন দেওয়া হয়েছে', 'Approved')}` : t('অনুরোধ বাতিল হয়েছে', 'Request declined'))
      await onDone()
    } catch (e) {
      toast((e as Error).message)
      // 409: someone already decided it; show the current state.
      await onDone()
    } finally { setBusy(null) }
  }
  const who = [claim.agent.organization, claim.agent.district].filter(Boolean).join(', ')
  return (
    <div className="notice info map-alert claim-card" role="group" aria-label={t('এজেন্টের অনুরোধ', 'Agent request')}>
      <div className="stack grow" style={{ gap: 8, padding: '4px 6px' }}>
        <div className="row" style={{ alignItems: 'flex-start' }}>
          <span aria-hidden><Mark name="handshake" frame="inline" /></span>
          <span className="grow">
            <b>{t(`${claim.agent.name} আপনার জমির তথ্য দেখতে ও হালনাগাদ করতে চান`, `${claim.agent.name} wants to manage your land records`)}</b>
            <span className="sub small" style={{ display: 'block' }}>
              {who && `${who} · `}{t('অনুমোদন দিলে তিনি আপনার জমি, স্ক্যান ও ফসলের তথ্য দেখতে পারবেন।', 'If you approve, they can see your land, scans and crops.')}
              {more > 0 && ` · ${t(`আরও ${num(more)}টি অনুরোধ`, `${more} more request${more > 1 ? 's' : ''}`)}`}
            </span>
          </span>
        </div>
        <div className="row">
          <button className="btn small grow" disabled={!!busy} onClick={() => decide('approve')}>{busy === 'approve' ? '…' : t('অনুমোদন দিন', 'Approve')}</button>
          <button className="btn small soft grow" disabled={!!busy} onClick={() => decide('decline')}>{busy === 'decline' ? '…' : t('না', 'Decline')}</button>
        </div>
      </div>
    </div>
  )
}

type AgentData = {
  fields: Field[]
  visit_queue: Field[]
  farmers: { id: number; name: string; village?: string; fields_count: number }[]
  stats: { farmers: number; lands: number; due: number; scans_today: number }
  /** Farmers who already had an account and have not yet approved this agent. */
  pending_claims?: { id: number; farmer: { id: number; name: string; village?: string | null }; created_at: string }[]
}

export function AgentHome() {
  const { t, num } = useApp()
  const { data, cachedAt, reload } = useData<AgentData>('/dashboard/agent')
  const stage = useRef<StageHandle>(null)
  const [drawing, setDrawing] = useState(false)
  const [farmerId, setFarmerId] = useState<number | null>(null)
  const [picking, setPicking] = useState(false)
  const [registering, setRegistering] = useState(false)
  const steps = addLandSteps(t, true)

  // The Farmers page sends the agent here to draw land for the farmer they chose.
  useEffect(() => {
    const id = Number(new URLSearchParams(window.location.search).get('addLandFor'))
    if (!id) return
    window.history.replaceState(null, '', '/')
    setFarmerId(id)
    setDrawing(true)
  }, [])

  const draw = (id: number) => { setFarmerId(id); setPicking(false); setRegistering(false); setDrawing(true) }
  const farmer = data?.farmers.find((f) => f.id === farmerId)
  const pending = data?.pending_claims?.length ?? 0

  // A link can name a farmer who is not this agent's; land must never be drawn with no owner.
  useEffect(() => {
    if (data && farmerId && !farmer) { setFarmerId(null); setDrawing(false) }
  }, [data, farmerId, farmer])

  return (
    <MapStage ref={stage} fields={data?.fields ?? []} onChange={reload} showFarmer drawing={drawing} onDrawingChange={setDrawing} drawFarmer={farmer} onDrawBack={() => { setDrawing(false); setPicking(true) }}>
      <div className="hud-top"><HudCached cachedAt={cachedAt} />
        <div className="glass hud-pill grow row between">
          <div className="grow"><b>{t('আজকের ভিজিট', "Today's visits")}</b><div className="sub small">{num(data?.stats.due ?? 0)} {t('জমি বাকি', data?.stats.due === 1 ? 'land due' : 'lands due')} · {num(data?.stats.scans_today ?? 0)} {t('স্ক্যান হয়েছে', 'scanned')}{pending > 0 && ` · ${t(`${num(pending)}টি অনুমোদনের অপেক্ষায়`, `${pending} awaiting approval`)}`}</div></div>
          <button className="btn small" onClick={() => setPicking(true)}>➕ {t('জমি যোগ করুন', 'Add land')}</button>
        </div>
        <AlertBell />
      </div>

      {picking && (
        <Sheet overMap title={t('নতুন জমি যোগ করুন', 'Add new land')} onClose={() => { setPicking(false); setRegistering(false) }}>
          {registering ? (
            <>
              <StepBar steps={steps} step={1} title={t('নতুন কৃষকের তথ্য দিন', "Enter the new farmer's details")} hint={t('এরপর মানচিত্রে তাঁর জমি আঁকবেন', 'Next you will draw their land on the map')} />
              <FarmerForm label={`${t('যোগ করে জমি আঁকুন', 'Add and draw land')} →`} onBack={() => setRegistering(false)} onDone={async (f) => { await reload(); draw(f.id) }} />
            </>
          ) : (
            <>
              <StepBar steps={steps} step={1} title={t('এই জমি কোন কৃষকের?', 'Whose land is this?')} hint={t('কৃষকের নামে ট্যাপ করুন। এরপর মানচিত্রে জমি আঁকবেন।', "Tap the farmer's name. Next you will draw the land on the map.")} />
              {!data && <div className="skeleton" style={{ height: 120 }} />}
              {data && !data.farmers.length && <div className="sub">{t('এখনো কোনো কৃষক নেই। প্রথমে নিচের বোতাম থেকে কৃষক যোগ করুন।', 'You have no farmers yet. Add one with the button below first.')}</div>}
              {data && data.farmers.length > 0 && (
                <div className="group">
                  {data.farmers.map((f) => (
                    <button key={f.id} className="cell" onClick={() => draw(f.id)}>
                      <span className="icon-tile" aria-hidden><Mark name="farmer" /></span>
                      <span className="grow"><b>{f.name}</b><div className="sub small truncate">{[f.village, `${num(f.fields_count)} ${t('টি জমি', 'lands')}`].filter(Boolean).join(' · ')}</div></span>
                      <span aria-hidden>›</span>
                    </button>
                  ))}
                </div>
              )}
              {pending > 0 && (
                <div>
                  <div className="lbl">{t('কৃষকের অনুমোদনের অপেক্ষায়', 'Waiting for the farmer to approve')}</div>
                  <div className="group">
                    {data?.pending_claims?.map((c) => (
                      <div key={c.id} className="cell">
                        <span className="icon-tile" aria-hidden><Mark name="handshake" /></span>
                        <span className="grow"><b>{c.farmer.name}</b><div className="sub small truncate">{[c.farmer.village, t('অনুরোধ পাঠানো হয়েছে', 'Request sent')].filter(Boolean).join(' · ')}</div></span>
                      </div>
                    ))}
                  </div>
                </div>
              )}
              <button className="btn soft block" onClick={() => setRegistering(true)}>➕ {t('তালিকায় নেই? নতুন কৃষক যোগ করুন', 'Not listed? Add a new farmer')}</button>
            </>
          )}
        </Sheet>
      )}
      {!picking && (
        <div className="hud-bottom">
          <DisasterBanner />
          <div className="quests">
            {(data?.visit_queue ?? []).map((f) => <LandCard key={f.id} field={f} onOpen={() => stage.current?.open(f.id, 'scan')} />)}
            {data && !data.visit_queue.length && <div className="quest glass" style={{ cursor: 'default' }}><span className="icon-tile" aria-hidden><Mark name="done" /></span><b>{t('সব ভিজিট শেষ', 'All visits done')}</b></div>}
          </div>
        </div>
      )}
    </MapStage>
  )
}

type OfficerData = {
  district: string
  /** The officer's level and area: district (DD), upazila (UAO) or union (SAAO). */
  area?: { level: 'district' | 'upazila' | 'union'; bn: string; en: string } | null
  fields: Field[]
  stats: { lands: number; farmers: number; pending: number; urgent: number; weather_risk: number; reviewed_today: number; reviewed_week: number; unplaced?: number }
  /** Without ?per_page the whole district comes back, up to a cap; `truncated` says the cap was hit. */
  meta?: { page: number; per_page: number; total: number; pages: number; truncated?: boolean }
}

type Filter = 'all' | 'attention' | 'weather' | Health

export function OfficerHome() {
  const { t, num } = useApp()
  const { data, cachedAt, reload } = useData<OfficerData>('/dashboard/officer')
  const stage = useRef<StageHandle>(null)
  const [filter, setFilter] = useState<Filter>('attention')
  const radar = useData<OutbreakList>(data?.district ? `/outbreaks?district=${encodeURIComponent(data.district)}` : null)
  const [showRadar, setShowRadar] = useState(true)
  const outbreaks = useMemo(() => ({ list: radar.data?.outbreaks ?? [], visible: showRadar }), [radar.data, showRadar])

  const shown = useMemo(() => {
    const all = data?.fields ?? []
    if (filter === 'all') return all
    if (filter === 'weather') return all.filter((f) => f.weather_risk === 'high')
    if (filter === 'attention') return all.filter((f) => f.health_status === 'urgent' || f.health_status === 'treat')
    return all.filter((f) => f.health_status === filter)
  }, [data, filter])

  const chips: { id: Filter; label: string }[] = [
    { id: 'attention', label: `🚨 ${t('জরুরি দেখুন', 'Needs attention')} ${num(data?.stats.urgent ?? 0)}` },
    { id: 'all', label: `${t('সব জমি', 'All land')} ${num(data?.stats.lands ?? 0)}` },
    { id: 'weather', label: `⛈️ ${t('আবহাওয়া ঝুঁকি', 'Weather risk')} ${num(data?.stats.weather_risk ?? 0)}` },
    { id: 'watch', label: t(HEALTH.watch.bn, HEALTH.watch.en) },
    { id: 'healthy', label: t(HEALTH.healthy.bn, HEALTH.healthy.en) },
    { id: 'unknown', label: t(HEALTH.unknown.bn, HEALTH.unknown.en) },
  ]

  return (
    // The whole district stays on the map; the filter only narrows the land list.
    <MapStage ref={stage} fields={data?.fields ?? []} onChange={reload} showFarmer outbreaks={outbreaks}>
      <div className="hud-top"><HudCached cachedAt={cachedAt} />
        <div className="glass hud-pill grow row between">
          <div className="grow">
            <b className="truncate">{data?.area ? t(data.area.bn, data.area.en) : data?.district ?? '…'}</b>
            <div className="sub small truncate">{num(data?.stats.farmers ?? 0)} {t('কৃষক', 'farmers')} · {num(data?.stats.pending ?? 0)} {t('রিভিউ বাকি', 'reviews pending')}</div>
          </div>
          <div style={{ textAlign: 'right' }}><b style={{ fontSize: 20 }}>{num(data?.stats.reviewed_today ?? 0)}</b><div className="sub small">{t('আজ রিভিউ', 'reviewed today')}</div></div>
        </div>
        <AlertBell />
      </div>
      <div className="land-rail">
        {data?.area?.level === 'district' && (data.stats.unplaced ?? 0) > 0 && (
          <div className="notice warn map-alert" role="status">
            <span style={{ padding: '4px 6px' }}>{t(`${num(data.stats.unplaced ?? 0)}টি জমিতে উপজেলা বা ইউনিয়ন নেই, তাই উপজেলা ও ইউনিয়ন কর্মকর্তারা সেগুলো দেখতে পান না।`, `${data.stats.unplaced} lands have no upazila or union, so upazila and union officers cannot see them.`)}</span>
          </div>
        )}
        {data?.meta?.truncated && (
          <div className="notice warn map-alert" role="status">
            <span style={{ padding: '4px 6px' }}>{t(`মানচিত্রে ${num(data.fields.length)}টি জমি দেখানো হচ্ছে, মোট ${num(data.meta.total)}টি। রিভিউ তালিকা থেকে বাকিগুলো দেখুন।`, `Showing ${data.fields.length} of ${data.meta.total} lands on the map. Use the review list for the rest.`)}</span>
          </div>
        )}
        <div className="chips" style={{ padding: '0 12px' }}>
          {chips.map((c) => <button key={c.id} className={`chip glass${filter === c.id ? ' on' : ''}`} onClick={() => setFilter(c.id)}>{c.label}</button>)}
          <OutbreakToggle on={showRadar} onChange={setShowRadar} count={radar.data?.outbreaks.length ?? 0} />
        </div>
        <div className="quests">
          {shown.map((f) => <LandCard key={f.id} field={f} onOpen={() => stage.current?.open(f.id)} />)}
          {data && !shown.length && <div className="quest glass" style={{ cursor: 'default' }}><span className="icon-tile" aria-hidden><Mark name="leaf" /></span>{t('এই তালিকায় কোনো জমি নেই', 'No land in this list')}</div>}
        </div>
      </div>
    </MapStage>
  )
}

function LandCard({ field, onOpen }: { field: Field; onOpen: () => void }) {
  const { t, pick, num } = useApp()
  const h = HEALTH[field.health_status]
  return (
    <button className="quest glass" onClick={onOpen}>
      <span className="icon-tile" aria-hidden>{field.cycle ? <CropPicture crop={field.cycle.crop} /> : <Mark name="pin" />}</span>
      <span className="grow" style={{ minWidth: 0 }}>
        <b className="truncate" style={{ display: 'block' }}>{field.farmer?.name} · {field.name}</b>
        <span className="sub small truncate" style={{ display: 'block' }}>
          <span style={{ color: h.text, fontWeight: 600 }}>{t(h.bn, h.en)}</span> · {field.cycle ? pick(field.cycle) : t('ফসল নেই', 'No crop')} · {areaText(field.area_acres, num, t)}
        </span>
      </span>
    </button>
  )
}
