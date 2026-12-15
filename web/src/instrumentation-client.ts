// Browser error reporting. NEXT_PUBLIC_SENTRY_DSN is inlined at build time (a Docker
// build arg); when it is empty the import below is dead code and no SDK is shipped.
const dsn = process.env.NEXT_PUBLIC_SENTRY_DSN

if (dsn) {
  import('@sentry/nextjs').then((Sentry) => {
    Sentry.init({
      dsn,
      environment: process.env.NEXT_PUBLIC_SENTRY_ENVIRONMENT || process.env.NODE_ENV,
      tracesSampleRate: 0,
      // Bodies carry phone numbers and query strings carry photo signatures: collect none of it.
      dataCollection: { userInfo: false, cookies: false, httpHeaders: false, httpBodies: [], urlQueryParams: false },
    })
  })
}
