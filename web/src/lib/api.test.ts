import { afterEach, describe, expect, it, vi } from 'vitest'
import { api, ApiError, setApiLocale } from './api'

function reply(status: number, body: unknown, headers: Record<string, string> = {}) {
  vi.stubGlobal('fetch', vi.fn(async () => new Response(body === null ? 'not json' : JSON.stringify(body), { status, headers })))
}

async function failure(): Promise<ApiError> {
  try {
    await api('/x')
  } catch (e) {
    return e as ApiError
  }
  throw new Error('expected a failure')
}

afterEach(() => {
  vi.unstubAllGlobals()
  setApiLocale('bn')
})

describe('API error messages', () => {
  it('shows the first field error, which the server already wrote in Bangla', async () => {
    reply(422, { message: 'The given data was invalid.', errors: { phone: ['ফোন নম্বর দিতে হবে।'] } })
    expect((await failure()).message).toBe('ফোন নম্বর দিতে হবে।')
  })

  it('uses the English text the server sends when English is chosen', async () => {
    setApiLocale('en')
    reply(422, { message: 'সীমা ছাড়িয়েছে', message_en: 'Over the listing cap' })
    expect((await failure()).message).toBe('Over the listing cap')
  })

  it('turns Laravel\'s English throttle into a wait time in Bangla digits', async () => {
    reply(429, { message: 'Too Many Attempts.' }, { 'Retry-After': '125' })
    expect((await failure()).message).toContain('৩ মিনিট')
  })

  it('hides server error text from farmers and keeps the status', async () => {
    reply(500, { message: 'SQLSTATE[42P01]: relation missing' })
    const e = await failure()
    expect(e.status).toBe(500)
    expect(e.message).not.toContain('SQLSTATE')
  })

  it('reports no network as offline, so callers can queue the work', async () => {
    vi.stubGlobal('fetch', vi.fn(async () => { throw new TypeError('Failed to fetch') }))
    const e = await failure()
    expect(e.network).toBe(true)
    expect(e.message).toContain('ইন্টারনেট')
  })

  it('returns the body on success', async () => {
    reply(200, { ok: 1 })
    await expect(api('/x')).resolves.toEqual({ ok: 1 })
  })
})
