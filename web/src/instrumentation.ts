// Server-side error reporting. Sentry loads only when SENTRY_DSN (or NEXT_PUBLIC_SENTRY_DSN)
// is set at runtime; otherwise this file does nothing. We deliberately do not wrap
// next.config.ts with withSentryConfig (no source-map upload) to keep that file simple.
import type { Instrumentation } from 'next'

const dsn = process.env.SENTRY_DSN || process.env.NEXT_PUBLIC_SENTRY_DSN

export async function register() {
  if (!dsn) return
  const Sentry = await import('@sentry/nextjs')
  Sentry.init({
    dsn,
    environment: process.env.SENTRY_ENVIRONMENT || process.env.NODE_ENV,
    tracesSampleRate: Number(process.env.SENTRY_TRACES_SAMPLE_RATE || 0),
    // Bodies carry phone numbers and query strings carry photo signatures: collect none of it.
    dataCollection: { userInfo: false, cookies: false, httpHeaders: false, httpBodies: [], urlQueryParams: false },
  })
}

export const onRequestError: Instrumentation.onRequestError = async (...args) => {
  if (!dsn) return
  const Sentry = await import('@sentry/nextjs')
  Sentry.captureRequestError(...args)
}
