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

/* ---------- Disaster Shield ---------- */

export type DisasterType = 'flood' | 'flash_flood' | 'cyclone' | 'hailstorm' | 'drought' | 'cold_wave'
export type DamageType = 'submerged' | 'washed_away' | 'lodging' | 'hail' | 'dried' | 'cold_injury' | 'sand_cast' | 'other'
export type DamageStatus = 'pending' | 'approved' | 'adjusted' | 'rejected'

export type DisasterEvent = {
  id: number
  type: DisasterType
  type_label: Localized
  name: string
  districts: string[]
  upazilas: string[]
  starts_on: string
  ends_on: string | null
  status: 'suggested' | 'active' | 'closed'
  source: string
  note: string | null
  declared_by: string | null
  notified_at: string | null
  accepts_reports: boolean
  can_manage: boolean
  is_demo: boolean
  stats: { reports: number; pending: number; verified: number; verified_loss_kg: number; verified_loss_bdt: number }
  my_fields: { id: number; name: string; village: string | null; farmer_id: number; farmer: string | null; report_id: number | null; report_status: DamageStatus | null }[]
}

export type DisasterMeta = {
  types: Record<DisasterType, Localized>
  damage_types: Record<DamageType, Localized & { default_pct: number }>
}
export type DisasterList = DisasterMeta & { events: DisasterEvent[]; can_declare: boolean }

export type DamageReport = {
  id: number
  event_id: number
  event: { id: number; name: string; type: DisasterType } | null
  field: { id: number; name: string; village: string | null } | null
  farmer: { id: number; name: string; phone?: string } | null
  submitted_by: string | null
  on_behalf: boolean
  crop: string
  crop_label: Localized
  damage_type: DamageType
  damage_label: Localized
  loss_pct: number
  area_acres: number
  expected_kg: number
  price_per_kg: number
  price_source: string
  loss_kg: number
  loss_bdt: number
  status: DamageStatus
  verified_loss_pct: number | null
  verified_loss_kg: number | null
  verified_loss_bdt: number | null
  reviewer: string | null
  reviewed_at: string | null
  review_note: string | null
  note: string | null
  photos: number
  has_voice: boolean
  district: string | null
  upazila: string | null
  can_verify: boolean
  created_at: string
}

export type LossTotals = {
  farmers: number; reports: number; pending: number; verified: number; rejected: number
  hectares: number; verified_hectares: number; claimed_loss_kg: number; claimed_loss_bdt: number
  verified_loss_kg: number; verified_loss_tonnes: number; verified_loss_bdt: number
}
export type CropLoss = Omit<LossTotals, 'farmers'> & Localized & { crop: string }

export type DisasterSummary = {
  event_id: number
  scope: string
  totals: LossTotals
  districts: (LossTotals & { district: string; upazilas: (LossTotals & { upazila: string; crops: CropLoss[] })[] })[]
  crops: CropLoss[]
}
