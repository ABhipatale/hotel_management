import { useState } from 'react'
import { AlertTriangle, X } from 'lucide-react'
import { NavLink } from 'react-router-dom'
import { useApi } from '../lib/useApi'
import { useT } from '../i18n'

/** The owner's reminder: ingredients used in recipes that are at or below their alert level. Closing it hides it until another item runs low. */
export default function LowStockBar() {
  const t = useT()
  const { data } = useApi('/recipes/low-stock', { poll: 120000 })
  const [hidden, setHidden] = useState(() => { try { return (sessionStorage.getItem('hms.lowStock.closed') || '').split(',') } catch { return [] } })
  const fresh = (Array.isArray(data) ? data : []).filter((i) => !hidden.includes(String(i.id)))
  if (!fresh.length) return null
  const close = () => {
    const ids = data.map((i) => String(i.id))
    setHidden(ids)
    try { sessionStorage.setItem('hms.lowStock.closed', ids.join(',')) } catch { /* private mode */ }
  }
  return (
    <div role="status" className="flex items-center gap-2 bg-amber-100 px-4 py-1.5 text-[13px] font-semibold text-amber-900">
      <AlertTriangle className="h-4 w-4 shrink-0" />
      <NavLink to="/app/inventory" className="min-w-0 flex-1 truncate">{t('Stock running low')}: {fresh.map((i) => `${i.name} (${Number(i.quantity)} ${i.unit})`).join(', ')}</NavLink>
      <button onClick={close} aria-label={t('Close')} className="grid h-9 w-9 shrink-0 place-items-center rounded-full transition hover:bg-amber-200"><X className="h-4 w-4" /></button>
    </div>
  )
}
