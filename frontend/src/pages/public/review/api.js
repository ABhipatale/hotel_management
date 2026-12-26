// Small fetch client for the public review pages (the app's axios client would bring the login and every translation with it).
const BASE = `${import.meta.env.VITE_API_URL || '/api'}/public/reviews`

/** Rejects with { code, message, status }. code 'network' = no answer at all. */
export async function call(path, body, { timeout = 30000 } = {}) {
  const stop = new AbortController()
  const timer = setTimeout(() => stop.abort(), timeout)
  let r
  try {
    r = await fetch(BASE + path, {
      method: body ? 'POST' : 'GET',
      headers: { Accept: 'application/json', ...(body ? { 'Content-Type': 'application/json' } : {}) },
      body: body ? JSON.stringify(body) : undefined,
      signal: stop.signal,
    })
  } catch {
    throw { code: 'network', status: 0 }
  } finally {
    clearTimeout(timer)
  }
  const data = r.status === 204 ? null : await r.json().catch(() => null)
  if (!r.ok) throw { status: r.status, code: data?.code || (r.status === 429 ? 'too_many' : 'server') }
  return data
}

/** A random number for this browser tab, so refreshing the page is not counted as another visit. */
export function visitId() {
  const make = () => Array.from(crypto.getRandomValues(new Uint8Array(8)), (b) => b.toString(16).padStart(2, '0')).join('')
  try {
    const v = sessionStorage.getItem('rv.visit') || make()
    sessionStorage.setItem('rv.visit', v)
    return v
  } catch { return make() }
}

/** Counts a tap (never blocks or fails the tap itself). */
export const tell = (slug, type, session) => {
  fetch(`${BASE}/business/${slug}/event`, { method: 'POST', keepalive: true, headers: { 'Content-Type': 'application/json', Accept: 'application/json' }, body: JSON.stringify({ type, session }) }).catch(() => {})
}

/** The small puzzle that keeps scripts away from the AI button: find a number so that sha256("pass:number") starts with `bits` zero bits. */
export async function solve(session, bits, isStale) {
  if (!bits) return ''
  const enc = new TextEncoder()
  for (let n = 0; n < 5_000_000; n += 64) {
    if (isStale()) return null
    const hashes = await Promise.all(Array.from({ length: 64 }, (_, i) => crypto.subtle.digest('SHA-256', enc.encode(`${session}:${n + i}`))))
    for (let i = 0; i < 64; i++) {
      if (new DataView(hashes[i]).getUint32(0) >>> (32 - bits) === 0) return String(n + i)
    }
  }
  return null
}
