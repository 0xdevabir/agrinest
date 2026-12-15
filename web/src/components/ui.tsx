'use client'

import Link from 'next/link'
import { usePathname } from 'next/navigation'
import { useEffect, useRef, useState, type CSSProperties, type ReactNode } from 'react'
import { UnreadCount, useUnreadAlerts } from '@/components/alerts'
import { TabGlyph, type TabIcon } from '@/components/tab-icons'
import { useApp, type Role } from '@/lib/app'
import { moreLinksFor } from '@/lib/nav'
import { HEALTH, type Health } from '@/lib/types'
import { areaIn, weightIn } from '@/lib/units'

export function Sheet({ title, subtitle, onClose, children, overMap }: { title: ReactNode; subtitle?: ReactNode; onClose: () => void; children: ReactNode; overMap?: boolean }) {
  const [drag, setDrag] = useState(0)
  const start = useRef<number | null>(null)
  return (
    <>
      <div className={`scrim${overMap ? ' map-scrim' : ''}`} onClick={onClose} />
      <div className="sheet" role="dialog" aria-modal="true" style={drag ? { transform: `translateY(${drag}px)`, transition: 'none' } : undefined}>
        <div
          className="sheet-head"
          onPointerDown={(e) => { start.current = e.clientY; e.currentTarget.setPointerCapture(e.pointerId) }}
          onPointerMove={(e) => { if (start.current !== null) setDrag(Math.max(0, e.clientY - start.current)) }}
          onPointerUp={() => { if (drag > 90) onClose(); setDrag(0); start.current = null }}
        >
          <div className="grabber" />
          <div className="row between">
            <div className="grow">
              <h2 style={{ fontSize: 22, fontWeight: 700, letterSpacing: '-.01em' }} className="truncate">{title}</h2>
              {subtitle && <div className="sub truncate">{subtitle}</div>}
            </div>
            <button className="close" aria-label="Close" onPointerDown={(e) => e.stopPropagation()} onClick={onClose}>✕</button>
          </div>
        </div>
        <div className="sheet-body">{children}</div>
      </div>
    </>
  )
}

/** Shows every step of a flow by name, where the user is, and what to do right now. */
export function StepBar({ steps, step, title, hint }: { steps: string[]; step: number; title: ReactNode; hint?: ReactNode }) {
  const { num } = useApp()
  return (
    <div className="stepbar">
      <ol>
        {steps.map((label, i) => (
          <li key={label} className={i + 1 < step ? 'done' : i + 1 === step ? 'now' : ''} aria-current={i + 1 === step ? 'step' : undefined}>
            <i aria-hidden>{i + 1 < step ? '✓' : num(i + 1)}</i>{label}
          </li>
        ))}
      </ol>
      <b>{title}</b>
      {hint && <div className="sub small">{hint}</div>}
    </div>
  )
}

/** Back and forward controls for one step of a flow. The first step has nowhere to go back to. */
export function StepNav({ onBack, onNext, label, disabled, busy }: { onBack?: () => void; onNext: () => void; label?: ReactNode; disabled?: boolean; busy?: boolean }) {
  const { t } = useApp()
  return (
    <div className="row">
      {onBack && <button type="button" className="btn soft" disabled={busy} onClick={onBack}>← {t('পেছনে', 'Back')}</button>}
      <button type="button" className="btn grow" disabled={disabled || busy} onClick={onNext}>{busy ? '…' : label ?? `${t('পরের ধাপ', 'Next')} →`}</button>
    </div>
  )
}

/** Ends a flow: says what just happened and offers the next thing to do. */
export function FlowDone({ icon, title, body, children }: { icon: ReactNode; title: ReactNode; body?: ReactNode; children: ReactNode }) {
  return (
    <>
      <div className="flow-done">
        <div aria-hidden>{icon}</div>
        <h3>{title}</h3>
        {body && <p className="sub">{body}</p>}
      </div>
      {children}
    </>
  )
}

export function HealthPill({ status }: { status: Health }) {
  const { t } = useApp()
  const h = HEALTH[status]
  return <span className="pill" style={{ color: h.text, background: `${h.color}22` }}><i className="dot" style={{ background: h.color }} />{t(h.bn, h.en)}</span>
}

export function Segmented<T extends string>({ value, options, onChange }: { value: T; options: { id: T; label: string }[]; onChange: (v: T) => void }) {
  return (
    <div className="seg" role="tablist">
      {options.map((o) => <button key={o.id} type="button" role="tab" aria-selected={o.id === value} className={o.id === value ? 'on' : ''} onClick={() => onChange(o.id)}>{o.label}</button>)}
    </div>
  )
}

const TABS: Record<Role, { href: string; icon: TabIcon; bn: string; en: string }[]> = {
  farmer: [
    { href: '/', icon: 'field', bn: 'আমার খামার', en: 'My Farm' },
    { href: '/assistant', icon: 'chat', bn: 'কৃষি বন্ধু', en: 'Krishi Bondhu' },
    { href: '/market', icon: 'market', bn: 'বাজার', en: 'Market' },
    { href: '/profile', icon: 'medal', bn: 'প্রোফাইল', en: 'Profile' },
  ],
  agent: [
    { href: '/', icon: 'pin', bn: 'ভিজিট', en: 'Visits' },
    { href: '/farmers', icon: 'people', bn: 'কৃষক', en: 'Farmers' },
    { href: '/profile', icon: 'person', bn: 'প্রোফাইল', en: 'Profile' },
  ],
  officer: [
    { href: '/', icon: 'map', bn: 'এলাকা', en: 'Area' },
    { href: '/reviews', icon: 'review', bn: 'রিভিউ', en: 'Reviews' },
    { href: '/officer-questions', icon: 'chat', bn: 'প্রশ্ন', en: 'Questions' },
    { href: '/profile', icon: 'person', bn: 'প্রোফাইল', en: 'Profile' },
  ],
  admin: [
    { href: '/', icon: 'chart', bn: 'সারা দেশ', en: 'Nationwide' },
    { href: '/officers', icon: 'badge', bn: 'কর্মকর্তা', en: 'Officers' },
    { href: '/audit', icon: 'shield', bn: 'অডিট', en: 'Audit' },
    { href: '/profile', icon: 'person', bn: 'প্রোফাইল', en: 'Profile' },
  ],
  buyer: [
    { href: '/market', icon: 'market', bn: 'বাজার', en: 'Market' },
    { href: '/profile', icon: 'person', bn: 'প্রোফাইল', en: 'Profile' },
  ],
}

const MORE = '#more'
const under = (path: string, href: string) => (href === '/' ? path === '/' : path === href || path.startsWith(`${href}/`))

/**
 * The main tabs for the role, then "আরও / More", which opens a sheet of the pages in
 * lib/nav.ts. Add new pages there rather than here, so the bar never gets crowded.
 */
export function TabBar() {
  const { user, t } = useApp()
  const path = usePathname()
  // The tab answers the tap straight away; the page follows when it has loaded.
  const [tapped, setTapped] = useState<string | null>(null)
  const [open, setOpen] = useState(false)
  const unread = useUnreadAlerts()
  useEffect(() => { setTapped(null); setOpen(false) }, [path])
  if (!user) return null
  const extra = moreLinksFor(user.role)
  const tabs = TABS[user.role]
  const all = extra.length ? [...tabs, { href: MORE, icon: 'more' as TabIcon, bn: 'আরও', en: 'More' }] : tabs
  const current = tabs.find((tab) => under(path, tab.href))?.href ?? (extra.some((l) => under(path, l.href)) ? MORE : undefined)
  const active = open ? MORE : tapped ?? current
  const index = all.findIndex((tab) => tab.href === active)
  const showUnread = extra.some((l) => l.badge === 'alerts')
  return (
    <>
      <nav className={`tabbar glass${index < 0 ? ' none' : ''}`} aria-label="Main" style={{ '--n': all.length, '--i': Math.max(index, 0) } as CSSProperties}>
        {all.map((tab) => tab.href === MORE ? (
          <button
            key={MORE}
            type="button"
            className={active === MORE ? 'on' : ''}
            aria-haspopup="dialog"
            aria-expanded={open}
            aria-current={current === MORE ? 'page' : undefined}
            onClick={() => setOpen(true)}
          >
            <span className="tab-ico"><TabGlyph name="more" />{showUnread && <UnreadCount n={unread} className="on-tab" />}</span>{t(tab.bn, tab.en)}
          </button>
        ) : (
          <Link
            key={tab.href}
            href={tab.href}
            className={tab.href === active ? 'on' : ''}
            aria-current={tab.href === current ? 'page' : undefined}
            onClick={(e) => { if (tab.href !== current && !e.metaKey && !e.ctrlKey && !e.shiftKey) setTapped(tab.href) }}
          >
            <span className="tab-ico"><TabGlyph name={tab.icon} /></span>{t(tab.bn, tab.en)}
          </Link>
        ))}
      </nav>
      {open && (
        <Sheet title={t('আরও', 'More')} onClose={() => setOpen(false)}>
          <div className="group">
            {extra.map((l) => (
              <Link key={l.href} href={l.href} className="cell" aria-current={under(path, l.href) ? 'page' : undefined} onClick={() => setOpen(false)}>
                <span className="icon-tile tab-ico-tile" aria-hidden><span className="tab-ico"><TabGlyph name={l.icon} /></span></span>
                <b className="grow">{t(l.bn, l.en)}</b>
                {l.badge === 'alerts' && <UnreadCount n={unread} />}
                <span aria-hidden>›</span>
              </Link>
            ))}
          </div>
        </Sheet>
      )}
    </>
  )
}

export function Skeletons({ n = 3 }: { n?: number }) {
  return <div className="stack">{Array.from({ length: n }, (_, i) => <div key={i} className="skeleton" style={{ height: 84 }} />)}</div>
}

export function Empty({ icon, children }: { icon: ReactNode; children: ReactNode }) {
  return <div className="empty"><b aria-hidden>{icon}</b>{children}</div>
}

/** A weight in kg, shown in the unit chosen in the profile (kg/tonnes or maund). */
export function kg(value: number, num: (v: number | string) => string, t: (bn: string, en: string) => string) {
  const w = weightIn(value)
  return `${num(w.value)} ${t(w.bn, w.en)}`
}

/** An area in acres, shown in the unit chosen in the profile (acre, bigha or decimal). */
export function area(acres: number, num: (v: number | string) => string, t: (bn: string, en: string) => string) {
  const a = areaIn(acres)
  return `${num(a.value)} ${t(a.bn, a.en)}`
}

export function dateLabel(iso: string, lang: string) {
  return new Date(iso).toLocaleDateString(lang === 'bn' ? 'bn-BD' : 'en-GB', { day: 'numeric', month: 'short' })
}
