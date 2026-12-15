import { describe, expect, it } from 'vitest'
import { acres, crossingEdges, metres, overlaps, simplify, type Pt } from './landGeo'

// About 100 m x 100 m near Mymensingh: 1 hectare, 2.47 acres.
const lat = 24.75
const dLat = 100 / 111_195
const dLng = 100 / (111_195 * Math.cos((lat * Math.PI) / 180))
const square = (x0 = 90.4, y0 = lat): Pt[] => [[x0, y0], [x0 + dLng, y0], [x0 + dLng, y0 + dLat], [x0, y0 + dLat]]

describe('land geometry', () => {
  it('measures area and distance in real units', () => {
    expect(acres(square())).toBeCloseTo(2.471, 1)
    expect(metres([90.4, lat], [90.4, lat + dLat])).toBeCloseTo(100, 0)
    expect(acres(square().slice(0, 2))).toBe(0)
  })

  it('finds the crossing edges of a bow-tie and none in a square', () => {
    const [a, b, c, d] = square()
    expect(crossingEdges([a, b, c, d]).size).toBe(0)
    expect([...crossingEdges([a, c, b, d])].sort()).toEqual([0, 2])
  })

  it('lets neighbours share a boundary but not overlap', () => {
    const next = square(90.4 + dLng)
    expect(overlaps(square(), next)).toBe(false)
    const shifted = square(90.4 + dLng / 2)
    expect(overlaps(square(), shifted)).toBe(true)
  })

  it('thins a walked track but keeps the corners', () => {
    const [a, b, c] = square()
    const walk: Pt[] = [a, [(a[0] + b[0]) / 2, a[1] + 1e-7], b, [(b[0] + c[0]) / 2, (b[1] + c[1]) / 2], c]
    expect(simplify(walk, 2)).toEqual([a, b, c])
  })
})
