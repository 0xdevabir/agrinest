const CROPS = new Set([
  'rice', 'wheat', 'maize', 'potato', 'tomato', 'brinjal', 'onion', 'mustard', 'lentil', 'jute',
  'banana', 'beans', 'cabbage', 'cauliflower', 'chili', 'cucumber', 'mango', 'okra', 'potol', 'pumpkin', 'spinach',
])

/** Every picture ships as two WebP files: `<base>-160.webp` and `<base>-480.webp`. */
type Width = 160 | 480

function cropBase(id?: string | null) {
  return id && CROPS.has(id) ? `/crops/${id}` : '/crops/fallow'
}

/** A crop picture URL at one width, for plain `<img>` tags and map markers. */
export function cropSrc(id?: string | null, width: Width = 480) {
  return `${cropBase(id)}-${width}.webp`
}

export type Frame = 'tile' | 'chip' | 'inline' | 'hero' | 'badge' | 'empty' | 'card' | 'demo'

/** Rendered CSS width of each frame, so the browser downloads the smallest file that stays sharp. */
const FRAME_PX: Record<Frame, number> = { tile: 40, chip: 22, inline: 28, hero: 72, badge: 64, empty: 88, card: 160, demo: 36 }

/** `src` is a base path without size or extension. */
export function Picture({ src, frame = 'tile', alt = '', dim = false }: { src: string; frame?: Frame; alt?: string; dim?: boolean }) {
  const px = FRAME_PX[frame]
  return (
    <img
      className={`pic pic-${frame}${dim ? ' dim' : ''}`}
      src={`${src}-160.webp`}
      srcSet={`${src}-160.webp 160w, ${src}-480.webp 480w`}
      sizes={`${px}px`}
      width={px}
      height={px}
      alt={alt}
      decoding="async"
    />
  )
}

export function CropPicture({ crop, frame = 'tile', alt = '' }: { crop?: string | null; frame?: Frame; alt?: string }) {
  return <Picture src={cropBase(crop)} frame={frame} alt={alt} />
}

export type MarkName =
  | 'farmer' | 'agent' | 'officer' | 'buyer' | 'admin'
  | 'basket' | 'inbox' | 'handshake' | 'seedling' | 'camera'
  | 'pin' | 'done' | 'alert' | 'clipboard' | 'search'
  | 'lock' | 'people' | 'storm' | 'water' | 'fertilizer'
  | 'leaf' | 'harvest' | 'coins'

export function Mark({ name, frame = 'tile', alt = '', dim = false }: { name: MarkName; frame?: Frame; alt?: string; dim?: boolean }) {
  return <Picture src={`/marks/${name}`} frame={frame} alt={alt} dim={dim} />
}
