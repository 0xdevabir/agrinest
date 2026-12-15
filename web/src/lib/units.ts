/**
 * Local units. Farmers think in bigha, decimal (শতাংশ) and maund (মণ); the API always speaks
 * acres and kilograms. The choice is per device and only changes how numbers are shown.
 *
 * Bigha differs by region; 33 decimals is the common Bangladeshi standard (DAE uses it too).
 * One maund is taken as 40 kg, the trade unit used in local markets.
 */
export type AreaUnit = 'acre' | 'bigha' | 'decimal'
export type WeightUnit = 'kg' | 'maund'
export type Units = { area: AreaUnit; weight: WeightUnit }

export const DECIMALS_PER_ACRE = 100
export const DECIMALS_PER_BIGHA = 33
export const KG_PER_MAUND = 40

const KEY = 'agrinest.units'
const DEFAULT: Units = { area: 'acre', weight: 'kg' }
let current: Units = DEFAULT

export function getUnits(): Units { return current }

export function setUnits(u: Units) {
  current = u
  try { localStorage.setItem(KEY, JSON.stringify(u)) } catch { /* not persisted */ }
}

export function loadUnits(): Units {
  try {
    const saved = JSON.parse(localStorage.getItem(KEY) ?? 'null')
    if (saved && ['acre', 'bigha', 'decimal'].includes(saved.area) && ['kg', 'maund'].includes(saved.weight)) current = saved
  } catch { /* defaults */ }
  return current
}

const round = (v: number, places: number) => Math.round(v * 10 ** places) / 10 ** places

/** An area in acres, in the chosen unit. */
export function areaIn(acres: number, unit: AreaUnit = current.area): { value: number; bn: string; en: string } {
  if (unit === 'decimal') return { value: round(acres * DECIMALS_PER_ACRE, 1), bn: 'শতাংশ', en: 'decimal' }
  if (unit === 'bigha') return { value: round((acres * DECIMALS_PER_ACRE) / DECIMALS_PER_BIGHA, 2), bn: 'বিঘা', en: 'bigha' }
  return { value: round(acres, 2), bn: 'একর', en: acres === 1 ? 'acre' : 'acres' }
}

/** A weight in kg, in the chosen unit; tonnes for big kg amounts. */
export function weightIn(kg: number, unit: WeightUnit = current.weight): { value: number; bn: string; en: string } {
  if (unit === 'maund') return { value: round(kg / KG_PER_MAUND, kg >= 400 ? 0 : 1), bn: 'মণ', en: 'maund' }
  return kg >= 1000 ? { value: round(kg / 1000, 1), bn: 'টন', en: 't' } : { value: Math.round(kg), bn: 'কেজি', en: 'kg' }
}

/** Price per kg as price per maund when maunds are chosen. */
export function pricePer(perKg: number, unit: WeightUnit = current.weight): { value: number; bn: string; en: string } {
  return unit === 'maund' ? { value: Math.round(perKg * KG_PER_MAUND), bn: 'মণ', en: 'maund' } : { value: perKg, bn: 'কেজি', en: 'kg' }
}
