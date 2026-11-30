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

// ---- Krishi Passport ------------------------------------------------------------------------

export type PassportComponent = {
  id: string
  weight: number
  score: number
  points: number
  has_data: boolean
  label: Localized
  explain: Localized
  detail: Localized
}

export type PassportScore = {
  total: number
  band: 'strong' | 'good' | 'building' | 'thin'
  components: PassportComponent[]
  method: Localized
  not_used: string[]
  is_credit_decision: false
}

export type PassportPurpose = 'loan' | 'insurance' | 'buyer'
export type PassportScope = 'summary' | 'summary_map'
export type PassportSeason = Localized & { id: string }

export type Passport = {
  version: string
  issuer: string
  generated_at: string
  scope: PassportScope
  share: null | { purpose: PassportPurpose; expires_at: string; consent_ref?: string | number | null }
  demo: boolean
  farmer: {
    name: string
    district: string | null
    upazila: string | null
    member_since: string | null
    verified_by: { agent: null | { name: string }; officers: { name: string; organization: string | null; reviews: number }[] }
  }
  land: {
    fields: number
    area: { acres: number; decimal: number; bigha: number; hectare: number }
    seasons: (PassportSeason & { crops: string[] })[]
    plots: { name: string; district?: string; upazila?: string; area_decimal: number; crops: string[]; map?: { center: { lat: number; lng: number }; boundary: unknown } }[]
  }
  history: {
    cycles: {
      crop: string
      name: Localized
      variety: string | null
      season: PassportSeason
      sown_on: string
      harvested_on: string | null
      status: string
      area_decimal: number
      actual_kg: number | null
      estimate_kg: number | null
      baseline: 'district' | 'national'
      ratio: number | null
    }[]
    harvested: number
    avg_ratio: number | null
  }
  care: {
    scans: number
    reviewed: number
    verdicts: Record<string, number>
    guidance: number
    guidance_done: number
    guidance_done_pct: number | null
    median_response_days: number | null
  }
  market: { deals: number; volume_kg: number; total_taka: number; listings_sold: number }
  score: PassportScore
  disclaimer: Localized
}

export type PassportShare = {
  id: number
  purpose: PassportPurpose
  scope: PassportScope
  state: 'active' | 'expired' | 'revoked'
  token: string | null
  path: string | null
  api_path: string | null
  snapshot_hash: string
  score: number
  consent_id: number | null
  expires_at: string
  revoked_at: string | null
  created_at: string
  view_count: number
  last_viewed_at: string | null
}

export type PassportView = { id: number; share_id: number; purpose: PassportPurpose | null; via: 'page' | 'api' | 'verify'; agent: string | null; viewer: string; at: string }

export type PassportMine = {
  passport: Passport
  shares: PassportShare[]
  views: PassportView[]
  options: { purposes: PassportPurpose[]; scopes: PassportScope[]; days: number[]; max_active: number }
  weights: Record<string, number>
}

export type PassportPublic = {
  passport: Passport
  verification: { verified: boolean; hash: string; signature: string; algorithm: string; signed_at: string; issuer: string; verify_url: string }
  share: { purpose: PassportPurpose; scope: PassportScope; expires_at: string; state: string }
  is_credit_decision: false
  disclaimer: Localized
}

export type PassportVerifyResult = { valid: boolean; authentic: boolean; hash_matches: boolean; signature_valid: boolean; issued: boolean; state: string | null; hash: string; message: string; message_en: string }
