/** Days before the end date from which a plan counts as "expiring" (same as the dashboard's "Expiring in 7 days"). */
const SOON_DAYS = 7

/** Where a company's plan stands today: { key: 'none' | 'expired' | 'expiring' | 'active', days } (days left, counted up). */
export function planState(sub) {
  if (!sub) return { key: 'none', days: 0 }
  const left = new Date(sub.ends_at) - Date.now()
  if (left <= 0 || ['expired', 'cancelled'].includes(sub.status)) return { key: 'expired', days: 0 }
  const days = Math.ceil(left / 86400000)
  return { key: days <= SOON_DAYS ? 'expiring' : 'active', days }
}
