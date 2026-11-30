/**
 * Shrinks a camera photo before upload: longest side 1600 px, JPEG at 0.8.
 * A 4–8 MB phone photo becomes roughly 200–400 KB, which matters on 3G.
 * Re-encoding through a canvas also drops all EXIF metadata (GPS, device), and the
 * decoders below apply the EXIF orientation first, so the pixels come out upright.
 */
const MAX_SIDE = 1600
const QUALITY = 0.8

type Decoded = { source: CanvasImageSource; width: number; height: number; release: () => void }

async function decode(file: Blob): Promise<Decoded> {
  if (typeof createImageBitmap === 'function') {
    try {
      const bitmap = await createImageBitmap(file, { imageOrientation: 'from-image' })
      return { source: bitmap, width: bitmap.width, height: bitmap.height, release: () => bitmap.close() }
    } catch { /* older engines reject the option or the format: fall back to <img> */ }
  }
  // <img> honours EXIF orientation by default (CSS image-orientation: from-image).
  const url = URL.createObjectURL(file)
  const img = new Image()
  img.decoding = 'async'
  img.src = url
  try {
    await img.decode()
  } catch (e) {
    URL.revokeObjectURL(url)
    throw e
  }
  return { source: img, width: img.naturalWidth, height: img.naturalHeight, release: () => URL.revokeObjectURL(url) }
}

export class PhotoError extends Error {}

export async function compressPhoto(file: Blob): Promise<Blob> {
  let decoded: Decoded
  try {
    decoded = await decode(file)
  } catch {
    throw new PhotoError('এই ছবিটি খোলা যাচ্ছে না। অন্য ছবি দিন / This photo cannot be opened. Try another one')
  }
  const scale = Math.min(1, MAX_SIDE / Math.max(decoded.width, decoded.height))
  const canvas = document.createElement('canvas')
  canvas.width = Math.max(1, Math.round(decoded.width * scale))
  canvas.height = Math.max(1, Math.round(decoded.height * scale))
  try {
    const ctx = canvas.getContext('2d')
    if (!ctx) throw new PhotoError('ছবি ছোট করা যাচ্ছে না / Could not resize the photo')
    ctx.imageSmoothingQuality = 'high'
    ctx.drawImage(decoded.source, 0, 0, canvas.width, canvas.height)
    const blob = await new Promise<Blob | null>((resolve) => canvas.toBlob(resolve, 'image/jpeg', QUALITY))
    if (!blob) throw new PhotoError('ছবি ছোট করা যাচ্ছে না / Could not resize the photo')
    return blob
  } finally {
    decoded.release()
    // Frees the bitmap memory at once; low-end phones run out quickly with several photos.
    canvas.width = 0
    canvas.height = 0
  }
}
