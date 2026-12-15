import { describe, expect, it } from 'vitest'
import { assess } from './photoQuality'

const SIDE = 256
function image(pixel: (x: number, y: number) => [number, number, number]) {
  const data = new Uint8ClampedArray(SIDE * SIDE * 4)
  for (let y = 0; y < SIDE; y++) for (let x = 0; x < SIDE; x++) {
    const [r, g, b] = pixel(x, y)
    data.set([r, g, b, 255], (y * SIDE + x) * 4)
  }
  return data
}

describe('photo quality', () => {
  it('passes a sharp, lit, green leaf', () => {
    const leaf = image((x, y) => ((x >> 3) + (y >> 3)) % 2 ? [60, 150, 50] : [90, 190, 70])
    expect(assess(leaf, 1200)).toEqual([])
  })

  it('flags dark, flat, grey and tiny photos', () => {
    expect(assess(image(() => [10, 20, 10]), 1200)).toEqual(expect.arrayContaining(['too_dark', 'blurry']))
    expect(assess(image(() => [128, 128, 128]), 1200)).toEqual(expect.arrayContaining(['blurry', 'not_a_leaf']))
    expect(assess(image(() => [250, 250, 250]), 100)).toEqual(expect.arrayContaining(['too_small', 'too_bright']))
  })
})
