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

/** Outbreak Radar. Areas are blurred circles at upazila/district level; `cases` is only sent to the district's own officer. */
export type RiskLevel = 'none' | 'low' | 'medium' | 'high'

export type Outbreak = {
  id: number
  disease: string
  disease_bn: string
  disease_en: string
  crop: string
  crop_bn: string
  crop_en: string
  district: string
  district_bn: string
  upazila: string | null
  case_count: number
  verified_count: number
  center: { lat: number; lng: number }
  radius_km: number
  first_seen_at: string | null
  last_seen_at: string | null
  trend: 'new' | 'growing' | 'stable' | 'declining' | null
  status: 'active' | 'resolved'
  risk: { score: number; level: RiskLevel; level_bn: string; level_en: string; favourability: number; why_bn: string | null; why_en: string | null; weather_cached: boolean }
  advice_bn: string
  advice_en: string
  cases?: { field_id: number; field_name: string; lat: number; lng: number; upazila: string | null; verified: boolean; scan_ids: number[]; last_scan_at: string | null }[]
  my_field?: { id: number; name: string } | null
  distance_km?: number
  alerted_at?: string
}

export type OutbreakList = {
  outbreaks: Outbreak[]
  districts: { district: string; district_bn: string; outbreaks: number; cases: number; verified: number; level: RiskLevel }[]
  config: { radius_km: number; window_days: number; min_cases: number }
}

export type DistrictRisk = {
  district: string
  district_bn: string
  risk: number
  level: RiskLevel
  disease: string
  disease_bn: string
  disease_en: string
  crop: string
  favourability: number
  proximity: number
  outbreaks: number
  cases: number
  verified: number
  has_forecast: boolean
  weather_cached: boolean
  days: { day: string; risk: number; level: RiskLevel }[]
  why_bn: string
  why_en: string
}

export type RiskForecast = { days: number; districts: DistrictRisk[]; weather_cached: boolean }

export const RISK: Record<RiskLevel, { color: string; text: string; bn: string; en: string }> = {
  high: { color: '#d9443f', text: '#ad2a25', bn: 'উচ্চ ঝুঁকি', en: 'High risk' },
  medium: { color: '#e07b2c', text: '#9a4a0f', bn: 'মাঝারি ঝুঁকি', en: 'Medium risk' },
  low: { color: '#d9a21b', text: '#7a5600', bn: 'কম ঝুঁকি', en: 'Low risk' },
  none: { color: '#4fa35b', text: '#2e6b38', bn: 'ঝুঁকি নেই', en: 'No risk' },
}

export const TREND: Record<string, { bn: string; en: string }> = {
  new: { bn: 'নতুন', en: 'New' },
  growing: { bn: 'বাড়ছে', en: 'Growing' },
  stable: { bn: 'স্থির', en: 'Stable' },
  declining: { bn: 'কমছে', en: 'Declining' },
}
