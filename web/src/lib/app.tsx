'use client'

import { createContext, useCallback, useContext, useEffect, useMemo, useRef, useState, type ReactNode } from 'react'
import { ApiError, api, apiRequest, clearApiCache, getToken, setApiLocale, setToken } from './api'
import { saveAuth } from './scanQueue'
import { loadUnits, setUnits as saveUnits, type Units } from './units'

export type Lang = 'bn' | 'en'
export type Role = 'farmer' | 'agent' | 'officer' | 'buyer' | 'admin'
export type User = { id: number; name: string; phone: string; role: Role; buyer_type?: string; organization?: string; district?: string; upazila?: string; village?: string; union_name?: string; xp: number; is_demo?: boolean; officer_level?: 'district' | 'upazila' | 'union' | null }
/** What /auth/login, /auth/register and /auth/demo return. The token stops working at `expires_at`. */
export type Session = { token: string; expires_at?: string; user: User }

type Ctx = {
  lang: Lang
  setLang: (l: Lang) => void
  t: (bn: string, en: string) => string
  pick: (o: { bn?: string; en?: string } | null | undefined) => string
  num: (v: number | string) => string
  user: User | null
  ready: boolean
  signIn: (token: string, user: User) => void
  /** `local` skips the logout call, for when the server has already revoked the token. */
  signOut: (opts?: { local?: boolean }) => Promise<void>
  refreshUser: () => Promise<void>
  toast: (message: string) => void
  /** Bigha/decimal and maund for display; the API stays in acres and kg. */
  units: Units
  setUnits: (u: Units) => void
}

const AppContext = createContext<Ctx | null>(null)

/** Last answer per endpoint, so returning to a page shows it at once while it refreshes. */
const cache = new Map<string, { data: unknown; cachedAt: string | null }>()
const BN_DIGITS = '০১২৩৪৫৬৭৮৯'
/** The signed-in user, kept so the app still opens offline. */
const USER_KEY = 'agrinest.user'

function rememberUser(u: User | null) {
  try {
    if (u) localStorage.setItem(USER_KEY, JSON.stringify(u))
    else localStorage.removeItem(USER_KEY)
  } catch { /* not persisted */ }
}

function rememberedUser(): User | null {
  try { return JSON.parse(localStorage.getItem(USER_KEY) ?? 'null') } catch { return null }
}

export function AppProvider({ children }: { children: ReactNode }) {
  const [lang, setLangState] = useState<Lang>('bn')
  const [units, setUnitsState] = useState<Units>({ area: 'acre', weight: 'kg' })
  useEffect(() => { setUnitsState(loadUnits()) }, [])
  const [user, setUser] = useState<User | null>(null)
  const [ready, setReady] = useState(false)
  const [message, setMessage] = useState<string | null>(null)
  const timer = useRef<ReturnType<typeof setTimeout> | undefined>(undefined)

  const refreshUser = useCallback(async () => {
    try {
      const data = await api<{ user: User }>('/auth/me')
      setUser(data.user)
      rememberUser(data.user)
    } catch (e) {
      // Offline or the server is unreachable: carry on as the last signed-in user.
      const saved = e instanceof ApiError && e.network ? rememberedUser() : null
      if (!saved) throw e
      setUser(saved)
    }
  }, [])

  useEffect(() => {
    try {
      const saved = localStorage.getItem('agrinest.lang')
      // Set before the first request below, so its errors come back in the chosen language.
      if (saved === 'en' || saved === 'bn') { setLangState(saved); setApiLocale(saved) }
    } catch { /* default language */ }
    if (!getToken()) { setReady(true); return }
    refreshUser().catch(() => undefined).finally(() => setReady(true))
  }, [refreshUser])

  useEffect(() => { document.documentElement.lang = lang; setApiLocale(lang) }, [lang])

  // The service worker needs the current token to send queued scans in the background.
  useEffect(() => {
    if (!ready) return
    const token = getToken()
    saveAuth(user && token ? { token, userId: user.id } : null)
  }, [user, ready])

  const value = useMemo<Ctx>(() => ({
    lang,
    setLang: (l) => {
      setLangState(l)
      setApiLocale(l)
      try { localStorage.setItem('agrinest.lang', l) } catch { /* not persisted */ }
    },
    t: (bn, en) => (lang === 'bn' ? bn : en),
    pick: (o) => (o ? (lang === 'bn' ? o.bn ?? o.en : o.en ?? o.bn) ?? '' : ''),
    num: (v) => {
      const text = typeof v === 'number' ? v.toLocaleString('en-IN') : v
      return lang === 'bn' ? text.replace(/\d/g, (d) => BN_DIGITS[Number(d)]) : text
    },
    user,
    ready,
    signIn: (token, u) => {
      cache.clear()
      clearApiCache()
      setToken(token)
      rememberUser(u)
      setUser(u)
    },
    signOut: async (opts) => {
      if (!opts?.local) await api('/auth/logout', { method: 'POST' }).catch(() => undefined)
      setToken(null)
      rememberUser(null)
      cache.clear()
      clearApiCache()
      setUser(null)
    },
    refreshUser,
    toast: (m) => {
      setMessage(m)
      clearTimeout(timer.current)
      timer.current = setTimeout(() => setMessage(null), 2800)
    },
    units,
    setUnits: (u) => { saveUnits(u); setUnitsState(u) },
  }), [lang, user, ready, refreshUser, units])

  return (
    <AppContext.Provider value={value}>
      {children}
      {message && <div className="toast glass" role="status">{message}</div>}
    </AppContext.Provider>
  )
}

export function useApp() {
  const ctx = useContext(AppContext)
  if (!ctx) throw new Error('useApp must be inside AppProvider')
  return ctx
}

/**
 * Loads a GET endpoint; `reload` refetches without blanking what is on screen.
 * `cachedAt` is set (ISO time) when what is shown is a saved copy, not a fresh answer:
 * either the service worker answered from its cache or the request failed and the
 * last answer in memory is shown. Pair it with <CachedBadge>.
 */
export function useData<T>(path: string | null) {
  const [result, setResult] = useState<{ path: string | null; data: T | null; error: string | null; cachedAt: string | null } | null>(null)
  const wanted = useRef(path)
  wanted.current = path
  const reload = useCallback(async () => {
    if (!path) return
    try {
      const { data, cachedAt } = await apiRequest<T>(path)
      cache.set(path, { data, cachedAt })
      // A slow answer for a page already left must not replace the current one.
      if (wanted.current === path) setResult({ path, data, error: null, cachedAt })
    } catch (e) {
      const saved = cache.get(path)
      if (wanted.current === path) setResult({ path, data: (saved?.data as T) ?? null, error: (e as Error).message, cachedAt: saved ? saved.cachedAt ?? new Date().toISOString() : null })
    }
  }, [path])
  useEffect(() => { reload() }, [reload])
  const fresh = result?.path === path ? result : null
  const saved = path ? cache.get(path) : undefined
  return {
    data: fresh ? fresh.data : (saved?.data as T) ?? null,
    error: fresh?.error ?? null,
    cachedAt: fresh ? fresh.cachedAt : saved?.cachedAt ?? null,
    reload,
  }
}
