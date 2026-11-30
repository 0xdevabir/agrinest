'use client'

import maplibregl, { type Map as MapLibre, type MapMouseEvent } from 'maplibre-gl'
import 'maplibre-gl/dist/maplibre-gl.css'
import { useEffect, useRef, useState } from 'react'
import { getToken } from '@/lib/api'
import { useApp } from '@/lib/app'
import { RISK, type Outbreak } from '@/lib/types'

/**
 * Outbreak Radar on a MapLibre map: each outbreak is a blurred circle (rounded centre, padded radius
 * from the API) coloured by risk, plus a dot so it stays visible at country zoom. No farm, field or
 * name is ever drawn here (hard rule 7). The style has no glyphs, so the popup is plain DOM text.
 */

type T = (bn: string, en: string) => string
const SOURCE = 'outbreaks'
const LAYERS = ['outbreak-fill', 'outbreak-line', 'outbreak-dot'] as const

/** A circle of `km` around a point as a 48-sided polygon (equirectangular, fine at these sizes). */
function circle(lng: number, lat: number, km: number, steps = 48): number[][] {
  const dLat = km / 110.574
  const dLng = km / (111.32 * Math.cos((lat * Math.PI) / 180))
  const ring: number[][] = []
  for (let i = 0; i <= steps; i++) {
    const a = (i / steps) * 2 * Math.PI
    ring.push([lng + dLng * Math.cos(a), lat + dLat * Math.sin(a)])
  }
  return ring
}

function features(outbreaks: Outbreak[]): GeoJSON.FeatureCollection {
  return {
    type: 'FeatureCollection',
    features: outbreaks.flatMap((o) => {
      const props = { id: o.id, color: RISK[o.risk.level]?.color ?? RISK.low.color }
      return [
        { type: 'Feature' as const, geometry: { type: 'Polygon' as const, coordinates: [circle(o.center.lng, o.center.lat, o.radius_km)] }, properties: { ...props, kind: 'area' } },
        { type: 'Feature' as const, geometry: { type: 'Point' as const, coordinates: [o.center.lng, o.center.lat] }, properties: { ...props, kind: 'dot' } },
      ]
    }),
  }
}

/** Popup body built from text nodes only (API text is never parsed as HTML). */
function popupBody(o: Outbreak, t: T, num: (v: number) => string): HTMLElement {
  const el = document.createElement('div')
  el.className = 'outbreak-popup'
  const line = (text: string, tag = 'div', style = '') => {
    const n = document.createElement(tag)
    n.textContent = text
    if (style) n.setAttribute('style', style)
    el.appendChild(n)
  }
  const level = RISK[o.risk.level] ?? RISK.low
  line(t(o.disease_bn, o.disease_en), 'b')
  line(`${t(level.bn, level.en)} · ${o.upazila ? `${o.upazila}, ` : ''}${t(o.district_bn, o.district)}`, 'div', `color:${level.text};font-weight:600`)
  line(`${num(o.case_count)} ${t('টি ঘটনা', 'cases')} · ${num(o.verified_count)} ${t('টি নিশ্চিত', 'confirmed')}`)
  const why = t(o.risk.why_bn ?? '', o.risk.why_en ?? '')
  if (why) line(why, 'div', 'margin-top:4px;font-size:12px;opacity:.8')
  return el
}

/**
 * Adds (once) and refreshes the outbreak layers on a loaded map. Layers go under the land polygons
 * when the map has them, so the officer can still tap a field inside an outbreak area.
 */
export function syncOutbreakLayer(m: MapLibre, outbreaks: Outbreak[], visible: boolean, t: T, num: (v: number) => string) {
  const state = m as MapLibre & { __outbreaks?: { list: Outbreak[]; t: T; num: (v: number) => string } }
  state.__outbreaks = { list: outbreaks, t, num }

  if (!m.getSource(SOURCE)) {
    m.addSource(SOURCE, { type: 'geojson', data: features([]) })
    const before = m.getLayer('field-fill') ? 'field-fill' : undefined
    m.addLayer({ id: 'outbreak-fill', type: 'fill', source: SOURCE, filter: ['==', ['get', 'kind'], 'area'], paint: { 'fill-color': ['get', 'color'], 'fill-opacity': 0.2 } }, before)
    m.addLayer({ id: 'outbreak-line', type: 'line', source: SOURCE, filter: ['==', ['get', 'kind'], 'area'], paint: { 'line-color': ['get', 'color'], 'line-width': 2, 'line-dasharray': [2, 1.5] } }, before)
    m.addLayer({ id: 'outbreak-dot', type: 'circle', source: SOURCE, filter: ['==', ['get', 'kind'], 'dot'], paint: { 'circle-radius': ['interpolate', ['linear'], ['zoom'], 5, 7, 10, 4], 'circle-color': ['get', 'color'], 'circle-stroke-color': '#ffffff', 'circle-stroke-width': 2, 'circle-opacity': ['interpolate', ['linear'], ['zoom'], 9, 1, 11, 0], 'circle-stroke-opacity': ['interpolate', ['linear'], ['zoom'], 9, 1, 11, 0] } }, before)

    const open = (e: MapMouseEvent & { features?: maplibregl.MapGeoJSONFeature[] }) => {
      // A tap on a field opens the field, not the outbreak behind it.
      if (m.getLayer('field-fill') && m.queryRenderedFeatures(e.point, { layers: ['field-fill'] }).length) return
      const id = e.features?.[0]?.properties?.id
      const s = state.__outbreaks
      const o = s?.list.find((x) => x.id === id)
      if (!o || !s) return
      new maplibregl.Popup({ closeButton: true, maxWidth: '260px' }).setLngLat(e.lngLat).setDOMContent(popupBody(o, s.t, s.num)).addTo(m)
    }
    for (const layer of ['outbreak-fill', 'outbreak-dot']) {
      m.on('click', layer, open)
      m.on('mouseenter', layer, () => { m.getCanvas().style.cursor = 'pointer' })
      m.on('mouseleave', layer, () => { m.getCanvas().style.cursor = '' })
    }
  }

  ;(m.getSource(SOURCE) as maplibregl.GeoJSONSource).setData(features(outbreaks))
  for (const id of LAYERS) m.setLayoutProperty(id, 'visibility', visible ? 'visible' : 'none')
}

/** Toggle button for the layer, shared by the officer map and the national panel. */
export function OutbreakToggle({ on, onChange, count, className = 'chip glass' }: { on: boolean; onChange: (v: boolean) => void; count: number; className?: string }) {
  const { t, num } = useApp()
  return (
    <button className={`${className}${on ? ' on' : ''}`} aria-pressed={on} onClick={() => onChange(!on)}>
      🦠 {t('রোগ রাডার', 'Outbreak radar')} {num(count)}
    </button>
  )
}

const BD_CENTER: [number, number] = [90.35, 23.7]

/** A small light-base map of Bangladesh with only the outbreak layer (national panel, outbreaks page). */
export function OutbreakMap({ outbreaks, visible = true, height = 320, focus }: { outbreaks: Outbreak[]; visible?: boolean; height?: number; focus?: Outbreak | null }) {
  const { t, num, lang } = useApp()
  const box = useRef<HTMLDivElement>(null)
  const map = useRef<MapLibre | null>(null)
  const [loaded, setLoaded] = useState(false)

  useEffect(() => {
    if (!box.current) return
    const tiles = `${window.location.origin}/api/map/tiles/light/{z}/{x}/{y}?lang=${lang}`
    const m = new maplibregl.Map({
      container: box.current,
      center: BD_CENTER,
      zoom: 5.6,
      attributionControl: false,
      dragRotate: false,
      style: {
        version: 8,
        sources: { light: { type: 'raster', tiles: [tiles], tileSize: 256, maxzoom: 20, attribution: 'Atlas · Map data ©Google' } },
        layers: [{ id: 'light', type: 'raster', source: 'light' }],
      },
      // Tiles sit behind the signed-in API, which holds the map key server-side.
      transformRequest: (url) => (url.includes('/api/map/') ? { url, headers: { Authorization: `Bearer ${getToken()}` } } : { url }),
    })
    m.addControl(new maplibregl.AttributionControl({ compact: true }))
    m.addControl(new maplibregl.NavigationControl({ showCompass: false }), 'top-right')
    m.on('load', () => setLoaded(true))
    map.current = m
    return () => { m.remove(); map.current = null; setLoaded(false) }
    // The base language is fixed for the life of this small map.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [])

  useEffect(() => {
    const m = map.current
    if (!loaded || !m) return
    syncOutbreakLayer(m, outbreaks, visible, t, num)
  }, [outbreaks, visible, loaded, t, num])

  useEffect(() => {
    const m = map.current
    if (!loaded || !m || !focus) return
    m.flyTo({ center: [focus.center.lng, focus.center.lat], zoom: 9.5, essential: true })
  }, [focus, loaded])

  return <div ref={box} className="outbreak-map" style={{ height, borderRadius: 12, overflow: 'hidden' }} role="region" aria-label={t('রোগ প্রাদুর্ভাবের মানচিত্র', 'Outbreak map')} />
}
