export type Health = 'unknown' | 'healthy' | 'watch' | 'treat' | 'urgent'

export type Cycle = {
  id: number
  crop: string
  variety?: string | null
  en: string
  bn: string
  emoji: string
  sown_on: string
  expected_harvest_on: string
  progress: {
    day: number
    total_days: number
    pct: number
    harvest_in_days: number
    ready: boolean
    stage: { id: string; en: string; bn: string }
  }
}

export type Field = {
  id: number
  name: string
  boundary: { type: 'Polygon'; coordinates: number[][][] }
  lat: number
  lng: number
  area_acres: number
  district?: string | null
  upazila?: string | null
  village?: string | null
  health_status: Health
  health_score: number | null
  last_scan_at: string | null
  weather_risk: 'none' | 'low' | 'medium' | 'high'
  farmer: { id: number; name: string; phone: string; village?: string | null } | null
  cycle: Cycle | null
}

export type Scan = {
  id: number
  field_id: number
  note?: string | null
  /**
   * analyzing: the AI is still working (async pipeline). pending: first look done, awaiting the officer.
   * needs_officer: the AI was unsure and sent it straight to the officer. reviewed: the officer gave a verdict.
   */
  status: ScanStatus
  verdict?: Health | null
  reviewer?: string | null
  submitted_by?: string | null
  created_at: string
  /** Whatever URL the API gives (may be signed and short-lived). */
  photos: string[]
  /** Null while the AI is still analysing. */
  ai: ScanAI | null
  field?: Field
}

export type ScanStatus = 'analyzing' | 'pending' | 'needs_officer' | 'reviewed' | 'failed'

export type Prediction = { label: string; name_en?: string; name_bn?: string; confidence: number }

export type ScanAI = {
  label: string
  name_en: string
  name_bn: string
  confidence: number
  severity: string
  summary_en: string
  summary_bn: string
  steps_en: string[]
  steps_bn: string[]
  /** model (our ONNX classifier), nova (Amazon Nova) or heuristic (colour check). */
  source: string
  chemical_note_en: string
  chemical_note_bn: string
  /** Top classes, best first; empty for the older heuristic answers. */
  predictions: Prediction[]
  model_version?: string | null
}

export type Guidance = {
  id: number
  field_id: number
  field_name?: string | null
  priority: 'normal' | 'urgent'
  title: string
  body: string
  due_on?: string | null
  done_at?: string | null
  officer?: string | null
  created_at: string
}

export type Localized = { en: string; bn: string }

export type FieldDetail = Field & {
  weather: null | {
    place?: string
    current: { condition: string; temp_c: number; humidity: number; rain_chance: number; wind_kph: number; icon?: string }
    daily: { day: string; condition: string; high_c: number; rain_chance: number; icon?: string }[]
  }
  weather_synced_at: string | null
  alerts: (Localized & { code: string; level: 'low' | 'medium' | 'high' })[]
  advice: (Localized & { icon: string })[]
  yield: null | { low_kg: number; mid_kg: number; high_kg: number; potential_kg: number; confidence: string; seasons_learned: number }
  next_crops: (Localized & { crop: string; emoji: string; score: number; expected_kg: number; expected_value_bdt: number; reasons: Localized[] })[]
  scans: Scan[]
  guidance: Guidance[]
  history: (Localized & { id: number; crop: string; emoji: string; harvested_on: string | null; actual_yield_kg: number | null })[]
}

export type Crop = Localized & { id: string; emoji: string; days: number; reference_price: number }

/** `color` paints map fills and dots; `text` is a darker shade that keeps 4.5:1 contrast on light backgrounds. */
export const HEALTH: Record<Health, { color: string; text: string; bn: string; en: string }> = {
  healthy: { color: '#4fa35b', text: '#2e6b38', bn: 'সুস্থ', en: 'Healthy' },
  watch: { color: '#d9a21b', text: '#7a5600', bn: 'নজরে রাখুন', en: 'Watch' },
  treat: { color: '#e07b2c', text: '#9a4a0f', bn: 'চিকিৎসা দরকার', en: 'Needs care' },
  urgent: { color: '#d9443f', text: '#ad2a25', bn: 'জরুরি', en: 'Urgent' },
  unknown: { color: '#3a9db0', text: '#1d6573', bn: 'স্ক্যান হয়নি', en: 'Not scanned' },
}

/** Krishi Bondhu (কৃষি বন্ধু): one question and its grounded answer. */
export type AssistantCitation = { id: string; title: string; title_en: string; source: string; url: string | null }

export type AssistantMessage = {
  id: number
  question: string
  answer_bn: string
  answer_en: string
  citations: AssistantCitation[]
  confidence: 'low' | 'medium' | 'high'
  needs_officer: boolean
  safety_flags: string[]
  mode: 'ai' | 'cached' | 'guardrail' | 'off_topic'
  cached: boolean
  cached_label: Localized | null
  context: Localized[]
  field_id: number | null
  created_at: string
  officer_question: { id: number; status: 'open' | 'answered'; answer: string | null; answered_at: string | null; officer: string | null } | null
}

/** A farmer's question sent from Krishi Bondhu to the district officer. */
export type OfficerQuestion = {
  id: number
  question: string
  ai_answer: string | null
  status: 'open' | 'answered'
  answer: string | null
  answered_at: string | null
  officer: string | null
  farmer: { name: string; upazila: string | null } | null
  field: { id: number; name: string } | null
  district: string
  citations: AssistantCitation[]
  confidence: 'low' | 'medium' | 'high' | null
  safety_flags: string[]
  context: Localized[]
  created_at: string
}
