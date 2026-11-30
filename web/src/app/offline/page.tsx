import type { Metadata } from 'next'

export const metadata: Metadata = { title: 'অফলাইন · AgriNest' }

/** The service worker shows this for a page that was never opened while online. */
export default function OfflinePage() {
  return (
    <main className="page error-page" role="alert">
      <div aria-hidden className="error-icon">📴</div>
      <h1>ইন্টারনেট সংযোগ নেই</h1>
      <p>এই পাতাটি আগে খোলা হয়নি, তাই অফলাইনে দেখা যাচ্ছে না। আপনার খামারের পাতা অফলাইনেও খোলে।</p>
      <p className="sub small" lang="en">You are offline and this page was not saved yet. Your farm page still opens offline.</p>
      <div className="stack">
        {/* A full navigation on purpose, so the service worker serves the cached farm page. */}
        {/* eslint-disable-next-line @next/next/no-html-link-for-pages */}
        <a className="btn block" href="/">আমার খামার / My farm</a>
      </div>
    </main>
  )
}
