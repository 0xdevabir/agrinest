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
  union_name?: string | null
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
  /** The officer's diagnosis (a disease id), when they confirmed or corrected the AI. */
  officer_label?: string | null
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
  /** The model was not confident enough: the scan went straight to the officer. */
  unsure?: boolean
  /** Photo problems the model noticed: blurry, too_dark, too_bright, too_small, not_a_leaf. */
  quality_flags?: string[]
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

/** GET /api/prices (one entry per commodity) and GET /api/prices?commodity= (`series` included). */
export type PriceScope = 'district' | 'national' | 'reference'
export type PriceAction = 'sell' | 'hold' | 'wait' | 'unknown'
export type PriceSummary = {
  commodity: string
  label: Localized
  district: string | null
  scope: PriceScope
  unit: 'kg'
  currency: 'BDT'
  latest: null | { price_per_kg: number; date: string | null; kind: string; markets?: number }
  trend: { d7_pct: number | null; d30_pct: number | null; mean30: number | null; slope_per_day: number | null }
  series?: { date: string; price_per_kg: number }[]
  last_updated: string | null
  source: string | null
  sources: string[]
  cached: boolean
  stale: boolean
  hint: Localized & { action: PriceAction; diff_from_mean_pct: number | null }
  disclaimer?: Localized
}
export type PriceList = { prices: PriceSummary[]; district: string | null; disclaimer: Localized }

/** GET /api/consents. A purpose never answered has `version` null. */
export type ConsentPurpose = 'sms' | 'location' | 'photo_training'
export type Consent = { purpose: ConsentPurpose; label: Localized; granted: boolean; version: string | null; granted_at: string | null; withdrawn_at: string | null }
export type Consents = { version: string; consents: Consent[] }

/** GET /api/alerts: what was (or would have been) sent by SMS. */
export type AlertItem = { id: number; type: string; text: string; sms_status: string; created_at: string; sent_at: string | null }

/** An agent's request to manage a farmer (GET /api/claims, `claims` on /dashboard/farm). */
export type Claim = {
  id: number
  status: 'pending' | 'approved' | 'declined' | 'cancelled'
  agent: { id: number; name: string; phone: string; organization?: string | null; district?: string | null }
  created_at: string
  decided_at: string | null
}

export type FieldDetail = Field & {
  weather: null | {
    place?: string
    /** Which service gave the forecast; Open-Meteo is the fallback when Atlas is down. */
    source?: 'atlas' | 'open_meteo' | string
    /** True when both services failed and the last snapshot is being kept. */
    cached?: boolean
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
  /** F2 farm diary totals; absent when the farmer keeps no diary. */
  ledger?: { cycles_recorded: number; cost_tk: number; income_tk: number; verified_income_tk: number; profit_tk: number } | null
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
