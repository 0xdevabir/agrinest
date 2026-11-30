'use client'

import { useEffect } from 'react'

/** Any screen that crashes lands here. Bangla first, English below, and a way back. */
export default function ErrorPage({ error, reset }: { error: Error & { digest?: string }; reset: () => void }) {
  useEffect(() => { console.error(error) }, [error])
  const offline = typeof navigator !== 'undefined' && !navigator.onLine
  return (
    <main className="page error-page" role="alert">
      <div aria-hidden className="error-icon">{offline ? '📴' : '🌾'}</div>
      <h1>{offline ? 'ইন্টারনেট সংযোগ নেই' : 'কিছু একটা ভুল হয়েছে'}</h1>
      <p>{offline ? 'সংযোগ ফিরলে আবার চেষ্টা করুন। আগে দেখা তথ্য এখনো খোলা যাবে।' : 'আপনার তথ্য নিরাপদ আছে। আবার চেষ্টা করুন।'}</p>
      <p className="sub small" lang="en">{offline ? 'You are offline. Try again when the connection is back.' : 'Something went wrong. Your data is safe. Please try again.'}</p>
      <div className="stack">
        <button className="btn block" onClick={reset}>আবার চেষ্টা করুন / Try again</button>
        {/* A full reload on purpose: it resets a crashed app state. */}
        {/* eslint-disable-next-line @next/next/no-html-link-for-pages */}
        <a className="btn soft block" href="/">হোমে ফিরুন / Go home</a>
      </div>
      {error.digest && <p className="sub small">#{error.digest}</p>}
    </main>
  )
}
