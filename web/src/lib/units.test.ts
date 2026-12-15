import { describe, expect, it } from 'vitest'
import { areaIn, pricePer, weightIn } from './units'

describe('local units', () => {
  it('converts acres to bigha and decimal', () => {
    expect(areaIn(1, 'decimal')).toMatchObject({ value: 100, bn: 'শতাংশ' })
    expect(areaIn(0.33, 'bigha')).toMatchObject({ value: 1, bn: 'বিঘা' })
    expect(areaIn(2.5, 'bigha').value).toBeCloseTo(7.58, 2)
    expect(areaIn(1.234, 'acre')).toMatchObject({ value: 1.23, en: 'acres' })
  })

  it('converts kg to maund and prices to per-maund', () => {
    expect(weightIn(100, 'maund')).toMatchObject({ value: 2.5, bn: 'মণ' })
    expect(weightIn(4000, 'maund').value).toBe(100)
    expect(weightIn(2500, 'kg')).toMatchObject({ value: 2.5, en: 't' })
    expect(pricePer(32, 'maund')).toMatchObject({ value: 1280, bn: 'মণ' })
  })
})
