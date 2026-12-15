/**
 * A2: the same cheap photo checks the vision service makes (ml/serve/app.py `quality`), run in
 * the browser before upload, so a farmer on 3G hears "retake it" before sending, not after.
 * Keep the thresholds in step with the server.
 */
export type QualityFlag = 'too_small' | 'too_dark' | 'too_bright' | 'blurry' | 'not_a_leaf'

export const RETAKE: Record<QualityFlag, { bn: string; en: string }> = {
  too_small: { bn: 'ছবি খুব ছোট। পাতার কাছে গিয়ে তুলুন', en: 'Too small. Move closer to the leaf' },
  too_dark: { bn: 'ছবি অন্ধকার। আলোতে তুলুন', en: 'Too dark. Take it in daylight' },
  too_bright: { bn: 'ছবিতে আলো বেশি। ছায়ায় তুলুন', en: 'Too bright. Take it in shade' },
  blurry: { bn: 'ছবি ঝাপসা। ফোন স্থির রেখে ফোকাস করুন', en: 'Blurry. Hold still and tap to focus' },
  not_a_leaf: { bn: 'পাতা দেখা যাচ্ছে না। আক্রান্ত পাতা কাছ থেকে তুলুন', en: 'No leaf found. Photograph the affected leaf up close' },
}

const SIDE = 256

/** Flags for a SIDE×SIDE RGBA image; `minSide` is the original photo's shorter side. */
export function assess(rgba: Uint8ClampedArray, minSide: number, side = SIDE): QualityFlag[] {
  const flags: QualityFlag[] = []
  if (minSide < 128) flags.push('too_small')
  const n = side * side
  const gray = new Float32Array(n)
  let sum = 0
  let plant = 0
  for (let i = 0; i < n; i++) {
    const r = rgba[i * 4], g = rgba[i * 4 + 1], b = rgba[i * 4 + 2]
    gray[i] = (r + g + b) / 3
    sum += gray[i]
    if ((g > b * 1.05 && g + r > 2.2 * b) || (r > 90 && g > 70 && b < 0.75 * g)) plant++
  }
  const brightness = sum / n
  if (brightness < 40) flags.push('too_dark')
  else if (brightness > 225) flags.push('too_bright')

  let lapSum = 0
  let lapSq = 0
  let count = 0
  for (let y = 1; y < side - 1; y++) {
    for (let x = 1; x < side - 1; x++) {
      const i = y * side + x
      const lap = -4 * gray[i] + gray[i - side] + gray[i + side] + gray[i - 1] + gray[i + 1]
      lapSum += lap
      lapSq += lap * lap
      count++
    }
  }
  const variance = lapSq / count - (lapSum / count) ** 2
  if (variance < 25) flags.push('blurry')
  if (plant / n < 0.15) flags.push('not_a_leaf')
  return flags
}

/** Checks a (compressed) photo. Never throws: an unreadable check simply reports nothing. */
export async function checkPhoto(blob: Blob): Promise<QualityFlag[]> {
  try {
    const bitmap = await createImageBitmap(blob)
    const canvas = document.createElement('canvas')
    canvas.width = SIDE
    canvas.height = SIDE
    const ctx = canvas.getContext('2d', { willReadFrequently: true })
    if (!ctx) return []
    ctx.drawImage(bitmap, 0, 0, SIDE, SIDE)
    const minSide = Math.min(bitmap.width, bitmap.height)
    bitmap.close()
    return assess(ctx.getImageData(0, 0, SIDE, SIDE).data, minSide)
  } catch {
    return []
  }
}
