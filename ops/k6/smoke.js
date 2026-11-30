// k6 smoke / light load test for the AgriNest hero read paths.
//
//   k6 run ops/k6/smoke.js                                   # local compose (127.0.0.1:8000)
//   BASE_URL=https://agrinest.webnest.app K6_PHONE=... K6_PASSWORD=... k6 run ops/k6/smoke.js
//   VUS=20 DURATION=2m k6 run ops/k6/smoke.js                # small load run
//
// Logs in ONCE in setup() (login is rate limited to 10/min per IP) and reuses the token.
// Target: p95 < 800 ms on these non-AI endpoints. Scan upload (AI) is deliberately excluded.
// Use a dedicated test account in production, never a real farmer's.
import http from 'k6/http'
import { check, group, sleep } from 'k6'

const BASE_URL = (__ENV.BASE_URL || 'http://127.0.0.1:8000').replace(/\/$/, '')
const PHONE = __ENV.K6_PHONE || '01700000001'
const PASSWORD = __ENV.K6_PASSWORD || 'password'

export const options = {
  vus: Number(__ENV.VUS || 2),
  duration: __ENV.DURATION || '30s',
  thresholds: {
    http_req_failed: ['rate<0.01'],
    'http_req_duration{kind:read}': ['p(95)<800'],
    checks: ['rate>0.99'],
  },
}

const json = { headers: { 'Content-Type': 'application/json', Accept: 'application/json' } }

export function setup() {
  const health = http.get(`${BASE_URL}/api/health`, { tags: { kind: 'health' } })
  check(health, { 'health 200': (r) => r.status === 200 })

  const res = http.post(`${BASE_URL}/api/auth/login`, JSON.stringify({ phone: PHONE, password: PASSWORD }), {
    ...json,
    tags: { kind: 'login' },
  })
  if (!check(res, { 'login 200': (r) => r.status === 200 && !!r.json('token') })) {
    throw new Error(`login failed with HTTP ${res.status}; set K6_PHONE / K6_PASSWORD`)
  }
  return { token: res.json('token'), role: res.json('user.role') }
}

// Endpoints every role can read, plus the dashboard for the logged-in role.
const DASHBOARD = { farmer: 'farm', officer: 'officer', agent: 'agent', admin: 'national' }

export default function (data) {
  const params = { headers: { ...json.headers, Authorization: `Bearer ${data.token}` }, tags: { kind: 'read' } }
  const dashboard = DASHBOARD[data.role] ? `/api/dashboard/${DASHBOARD[data.role]}` : null
  const paths = ['/api/auth/me', '/api/catalog', '/api/fields', '/api/guidance', '/api/market']
  if (dashboard) paths.push(dashboard)

  group('hero reads', () => {
    const responses = http.batch(paths.map((p) => ['GET', `${BASE_URL}${p}`, null, params]))
    responses.forEach((r, i) => check(r, { [`${paths[i]} 200`]: (x) => x.status === 200 }))
  })

  sleep(1)
}
