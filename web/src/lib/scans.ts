import { ApiError, api } from './api'
import type { ApiBody } from './api'
import type { Prediction, Scan, ScanAI, ScanStatus } from './types'

const STATUSES: ScanStatus[] = ['analyzing', 'pending', 'needs_officer', 'reviewed', 'failed']
const ANALYZING = new Set(['analyzing', 'analysing', 'queued', 'processing'])

function predictionsOf(ai: ApiBody | null | undefined): Prediction[] {
  const list = ai?.predictions ?? ai?.top3 ?? ai?.top_k ?? ai?.candidates
  if (!Array.isArray(list)) return []
  return list
    .filter((p) => p && typeof p.confidence === 'number')
    .map((p) => ({ label: String(p.label ?? p.class ?? ''), name_en: p.name_en, name_bn: p.name_bn, confidence: p.confidence }))
    .sort((a, b) => b.confidence - a.confidence)
    .slice(0, 3)
}

function aiOf(raw: ApiBody | null | undefined): ScanAI | null {
  if (!raw || typeof raw !== 'object' || (!raw.label && !raw.name_en && !raw.name_bn)) return null
  return {
    label: String(raw.label ?? ''),
    name_en: raw.name_en ?? raw.label ?? '',
    name_bn: raw.name_bn ?? raw.name_en ?? raw.label ?? '',
    confidence: typeof raw.confidence === 'number' ? raw.confidence : 0,
    severity: raw.severity ?? 'low',
    summary_en: raw.summary_en ?? '',
    summary_bn: raw.summary_bn ?? raw.summary_en ?? '',
    steps_en: Array.isArray(raw.steps_en) ? raw.steps_en : [],
    steps_bn: Array.isArray(raw.steps_bn) ? raw.steps_bn : Array.isArray(raw.steps_en) ? raw.steps_en : [],
    source: raw.source ?? 'heuristic',
    chemical_note_en: raw.chemical_note_en ?? '',
    chemical_note_bn: raw.chemical_note_bn ?? raw.chemical_note_en ?? '',
    predictions: predictionsOf(raw),
    model_version: raw.model_version ?? null,
    unsure: raw.unsure === true,
    quality_flags: Array.isArray(raw.quality_flags) ? raw.quality_flags : [],
  }
}

/**
 * Accepts both the old synchronous answer (`{ scan }` with the AI result, status pending)
 * and the async one (202 with `status: "analyzing"`), and fills in anything missing.
 */
export function normalizeScan(body: ApiBody | null | undefined): Scan {
  const raw = body?.scan ?? body ?? {}
  const ai = aiOf(raw.ai)
  if (ai && !ai.model_version && raw.model_version) ai.model_version = raw.model_version
  const status: ScanStatus = ANALYZING.has(raw.status)
    ? 'analyzing'
    : STATUSES.includes(raw.status) ? raw.status : ai ? 'pending' : 'analyzing'
  return {
    ...raw,
    status,
    ai,
    photos: Array.isArray(raw.photos) ? raw.photos.map((p: string | { url?: string } | null) => (typeof p === 'string' ? p : p?.url)).filter(Boolean) : [],
    created_at: raw.created_at ?? new Date().toISOString(),
  } as Scan
}

export const isAnalyzing = (scan: Scan) => scan.status === 'analyzing'

const sleep = (ms: number, signal: AbortSignal) => new Promise<void>((resolve) => {
  const id = setTimeout(resolve, ms)
  signal.addEventListener('abort', () => { clearTimeout(id); resolve() }, { once: true })
})

/**
 * Polls `GET /scans/{id}` with backoff (1.5 s, growing to 10 s) until the AI is done.
 * Network errors keep it polling; it gives up after about three minutes, or at once
 * if the server has no such endpoint yet. Resolves with the last scan seen.
 */
export async function pollScan(scan: Scan, opts: { signal: AbortSignal; onUpdate?: (scan: Scan) => void }): Promise<{ scan: Scan; gaveUp: boolean }> {
  let current = scan
  let delay = 1500
  const deadline = Date.now() + 3 * 60_000
  while (isAnalyzing(current) && !opts.signal.aborted) {
    if (Date.now() > deadline) return { scan: current, gaveUp: true }
    await sleep(delay, opts.signal)
    if (opts.signal.aborted) break
    delay = Math.min(10_000, Math.round(delay * 1.6))
    try {
      current = normalizeScan(await api(`/scans/${scan.id}`, { timeoutMs: 15_000 }))
      opts.onUpdate?.(current)
    } catch (e) {
      if (e instanceof ApiError && (e.status === 404 || e.status === 405 || e.status === 403)) return { scan: current, gaveUp: true }
    }
  }
  return { scan: current, gaveUp: false }
}
