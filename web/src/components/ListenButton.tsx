'use client'

import { useEffect, useRef, useState } from 'react'
import { useApp, type Lang } from '@/lib/app'

/** Best installed voice for the language: bn-BD, then bn-IN, then any Bangla voice. */
function pickVoice(voices: SpeechSynthesisVoice[], lang: Lang) {
  const norm = (v: SpeechSynthesisVoice) => v.lang.replace('_', '-').toLowerCase()
  const order = lang === 'bn' ? ['bn-bd', 'bn-in', 'bn'] : ['en-in', 'en-gb', 'en-us', 'en']
  for (const want of order) {
    const hit = voices.find((v) => norm(v) === want) ?? voices.find((v) => norm(v).startsWith(`${want}-`))
    if (hit) return hit
  }
  return null
}

function useVoice(lang: Lang) {
  const [voice, setVoice] = useState<SpeechSynthesisVoice | null>(null)
  useEffect(() => {
    if (typeof window === 'undefined' || !('speechSynthesis' in window)) return
    const synth = window.speechSynthesis
    // Android Chrome fills the voice list some time after load.
    const update = () => setVoice(pickVoice(synth.getVoices(), lang))
    update()
    synth.addEventListener('voiceschanged', update)
    return () => synth.removeEventListener('voiceschanged', update)
  }, [lang])
  return voice
}

/** Chrome stops long utterances after ~15 s, so speak sentence by sentence. */
function chunks(text: string) {
  return text.split(/(?<=[।.!?\n])\s+/).map((s) => s.trim()).filter(Boolean)
}

let current: symbol | null = null

/**
 * "শুনুন / Listen": reads advice aloud for farmers who find reading hard.
 * Renders nothing when the phone has no voice for the language (many have no Bangla voice).
 */
export function ListenButton({ text, lang: forced }: { text: string; lang?: Lang }) {
  const { t, lang: uiLang } = useApp()
  const lang = forced ?? uiLang
  const voice = useVoice(lang)
  const [speaking, setSpeaking] = useState(false)
  const id = useRef(Symbol('listen'))

  useEffect(() => () => {
    if (current === id.current) { window.speechSynthesis.cancel(); current = null }
  }, [])

  if (!voice || !text.trim()) return null

  const toggle = () => {
    const synth = window.speechSynthesis
    synth.cancel()
    if (speaking) { setSpeaking(false); current = null; return }
    current = id.current
    const parts = chunks(text)
    parts.forEach((part, i) => {
      const u = new SpeechSynthesisUtterance(part)
      u.voice = voice
      u.lang = voice.lang
      u.rate = 0.9
      if (i === parts.length - 1) u.onend = () => { if (current === id.current) { setSpeaking(false); current = null } }
      u.onerror = () => setSpeaking(false)
      synth.speak(u)
    })
    setSpeaking(true)
  }

  return (
    <button type="button" className="btn soft small listen" aria-pressed={speaking} onClick={toggle}>
      <span aria-hidden>{speaking ? '■' : '🔊'}</span>{speaking ? t('থামান', 'Stop') : t('শুনুন', 'Listen')}
    </button>
  )
}
