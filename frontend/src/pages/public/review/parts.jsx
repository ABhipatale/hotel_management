import { useState } from 'react'
import { Store } from 'lucide-react'
import { devUrl } from '../../../lib/image'
import { LANGS, useLang } from './lang'

export const cx = (...a) => a.filter(Boolean).join(' ')

const LOOK = {
  main: 'bg-brand text-white shadow-[0_10px_24px_-12px_rgb(23_100_95/.8)] hover:bg-brand-dark',
  line: 'bg-white text-ink ring-1 ring-line hover:bg-slate-50',
  quiet: 'text-brand hover:bg-brand-soft',
}
const btn = (look, className) => cx('inline-flex min-h-13 w-full select-none items-center justify-center gap-2.5 rounded-2xl px-5 text-[15px] font-bold transition active:scale-[.98] disabled:pointer-events-none disabled:opacity-45', LOOK[look], className)
export const Btn = ({ look = 'main', className, ...p }) => <button type="button" {...p} className={btn(look, className)} />
export const LinkBtn = ({ look = 'main', className, children, ...p }) => <a {...p} className={btn(look, className)}>{children}</a>

export function LangPick({ only, className }) {
  const { lang, choose, t } = useLang()
  const list = LANGS.filter(([c]) => !only || only.includes(c))
  if (list.length < 2) return null
  return (
    <div role="group" aria-label={t('language')} className={cx('inline-flex rounded-full bg-white/95 p-1 shadow-card ring-1 ring-line', className)}>
      {list.map(([c, name]) => (
        <button key={c} type="button" lang={c} aria-pressed={lang === c} onClick={() => choose(c)} className={cx('min-h-10 rounded-full px-3.5 text-[13px] font-bold transition', lang === c ? 'bg-brand text-white' : 'text-slate-600')}>{name}</button>
      ))}
    </div>
  )
}

export function Shell({ children }) {
  const { t } = useLang()
  return (
    <div className="flex min-h-dvh flex-col bg-canvas">
      <main className="mx-auto w-full max-w-lg flex-1 pb-8">{children}</main>
      <footer className="px-4 pb-[max(1.25rem,env(safe-area-inset-bottom))] pt-2 text-center text-xs text-muted">
        {t('powered')} <a href="https://abnexa.in" target="_blank" rel="noopener" className="font-bold text-slate-600 underline-offset-2 hover:underline">ABNEXA Software</a>
      </footer>
    </div>
  )
}

/** Shaped like the review page, so nothing jumps when it arrives. */
export const PageLoading = () => (
  <div aria-busy="true">
    <div className="skeleton h-40" />
    <div className="relative -mt-9 px-5">
      <div className="skeleton h-[72px] w-[72px] rounded-[1.25rem] ring-4 ring-canvas" />
      <div className="skeleton mt-4 h-7 w-3/5 rounded-lg" /><div className="skeleton mt-2.5 h-4 w-2/5 rounded-lg" />
      <div className="skeleton mt-8 h-32 rounded-[1.25rem]" /><div className="skeleton mt-4 h-44 rounded-[1.25rem]" />
    </div>
  </div>
)

export function Logo({ src, name, className }) {
  const [bad, setBad] = useState(false)
  return src && !bad
    ? <img src={devUrl(src)} alt="" decoding="async" onError={() => setBad(true)} className={cx('bg-white object-contain p-1.5', className)} />
    : <span aria-hidden="true" className={cx('grid place-items-center bg-brand text-2xl font-extrabold text-white', className)}>{name?.trim()[0]?.toUpperCase() || <Store className="h-6 w-6" />}</span>
}

export const Note = ({ children, tone = 'info' }) => children ? (
  <p role={tone === 'bad' ? 'alert' : 'status'} className={cx('animate-pop rounded-2xl px-4 py-3 text-sm leading-relaxed', tone === 'bad' ? 'bg-rose-50 text-rose-700' : 'bg-white text-slate-700 ring-1 ring-line')}>{children}</p>
) : null

export const where = (b) => [b.address, b.area, b.city].filter((x, i, a) => x && a.indexOf(x) === i).join(', ')
