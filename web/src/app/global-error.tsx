'use client'

/** Last resort when the root layout itself fails: no app styles or fonts are loaded here. */
export default function GlobalError({ reset }: { error: Error & { digest?: string }; reset: () => void }) {
  return (
    <html lang="bn">
      <body style={{ margin: 0, minHeight: '100dvh', display: 'grid', placeItems: 'center', background: '#f1f1f1', color: '#2f3737', fontFamily: '"Hind Siliguri", system-ui, sans-serif', textAlign: 'center', padding: 24 }}>
        <main role="alert" style={{ maxWidth: 420 }}>
          <div aria-hidden style={{ fontSize: 48 }}>🌾</div>
          <h1 style={{ fontSize: 24 }}>কিছু একটা ভুল হয়েছে</h1>
          <p>আপনার তথ্য নিরাপদ আছে। আবার চেষ্টা করুন।</p>
          <p lang="en" style={{ color: '#5a6463', fontSize: 14 }}>Something went wrong. Your data is safe. Please try again.</p>
          <button onClick={reset} style={{ minHeight: 50, padding: '0 24px', border: 0, borderRadius: 14, background: '#5f7a57', color: '#fff', font: 'inherit', fontWeight: 600, cursor: 'pointer' }}>
            আবার চেষ্টা করুন / Try again
          </button>
        </main>
      </body>
    </html>
  )
}
