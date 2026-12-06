import { createContext, useCallback, useContext, useState } from 'react'
import { AlertCircle } from 'lucide-react'
import { errMsg } from '../lib/api'
import { useT } from '../i18n'

const ToastCtx = createContext(null)
export const useToast = () => useContext(ToastCtx)

const SuccessIcon = () => (
  <span className="grid h-8 w-8 shrink-0 place-items-center rounded-full bg-emerald-500/20">
    <svg viewBox="0 0 24 24" className="h-5 w-5 text-emerald-400" fill="none" stroke="currentColor" strokeWidth="3" strokeLinecap="round" strokeLinejoin="round">
      <path className="check-path" d="M5 12.5l4.5 4.5L19 7.5" />
    </svg>
  </span>
)

export function ToastProvider({ children }) {
  const tr = useT()
  const [items, setItems] = useState([])
  const drop = useCallback((id) => setItems((i) => i.filter((x) => x.id !== id)), [])
  // action (optional): { label, onClick } = a small button inside the toast (e.g. "Printer settings" on a printer error); such a toast stays a bit longer
  const push = useCallback((kind, text, action = null) => {
    const id = Math.random().toString(36).slice(2)
    setItems((i) => [...i.slice(-2), { id, kind, text, action }])
    setTimeout(() => drop(id), action ? 7000 : 3800)
  }, [drop])
  const api = {
    success: (t) => push('ok', t),
    error: (e, opts) => push('err', typeof e === 'string' ? e : errMsg(e), opts?.action || null),
  }
  return (
    <ToastCtx.Provider value={api}>
      {children}
      <div aria-live="polite" className="pointer-events-none fixed inset-x-0 top-0 z-[80] flex flex-col items-center gap-2 px-4 pt-[max(env(safe-area-inset-top),0.75rem)]">
        {items.map((t) => (
          <div key={t.id} role="status" className="animate-toast pointer-events-auto flex w-full max-w-sm items-center gap-3 rounded-2xl bg-ink/95 px-3.5 py-3 text-sm font-medium text-white shadow-float ring-1 ring-white/10 backdrop-blur">
            {t.kind === 'ok' ? <SuccessIcon /> : <span className="grid h-8 w-8 shrink-0 place-items-center rounded-full bg-rose-500/20"><AlertCircle className="h-5 w-5 text-rose-400" /></span>}
            <span className="min-w-0 flex-1 leading-snug">{tr(t.text)}</span>
            {t.action && <button type="button" onClick={() => { drop(t.id); t.action.onClick() }} className="min-h-9 shrink-0 rounded-xl bg-white/15 px-3 text-xs font-bold text-white ring-1 ring-white/20 transition hover:bg-white/25 active:scale-95">{t.action.label}</button>}
          </div>
        ))}
      </div>
    </ToastCtx.Provider>
  )
}
