import { describe, expect, it } from 'vitest'
import { normalizeScan } from './scans'

describe('normalizeScan', () => {
  it('reads a model answer, including unsure and photo-quality flags', () => {
    const scan = normalizeScan({ scan: { id: 7, status: 'pending', photos: [{ url: '/a.jpg' }, '/b.jpg', null], ai: {
      label: 'unknown', name_en: 'Unclear', confidence: 0.41, severity: 'high', source: 'model', unsure: true,
      quality_flags: ['blurry'], model_version: 'cropguard-v1',
      predictions: [{ label: 'healthy', confidence: 0.3 }, { label: 'tungro', confidence: 0.41 }, { label: 'x' }],
    } } })
    expect(scan.status).toBe('pending')
    expect(scan.photos).toEqual(['/a.jpg', '/b.jpg'])
    expect(scan.ai?.unsure).toBe(true)
    expect(scan.ai?.quality_flags).toEqual(['blurry'])
    // Sorted by confidence, entries without a number dropped.
    expect(scan.ai?.predictions.map((p) => p.label)).toEqual(['tungro', 'healthy'])
    expect(scan.ai?.name_bn).toBe('Unclear')
  })

  it('treats a scan still being analysed as analyzing, with no AI yet', () => {
    expect(normalizeScan({ scan: { id: 1, status: 'queued', ai: null } })).toMatchObject({ status: 'analyzing', ai: null })
    expect(normalizeScan({ id: 2 }).status).toBe('analyzing')
  })

  it('never reports an old answer without the flag as unsure', () => {
    const scan = normalizeScan({ scan: { id: 3, status: 'reviewed', ai: { label: 'rice_blast', confidence: 0.9 } } })
    expect(scan.ai?.unsure).toBe(false)
    expect(scan.ai?.quality_flags).toEqual([])
  })
})
