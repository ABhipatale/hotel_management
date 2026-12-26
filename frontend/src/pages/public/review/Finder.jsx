import { useEffect, useRef, useState } from 'react'
import { useNavigate } from 'react-router-dom'
import { ChevronRight, LocateFixed, MapPin, Search, X } from 'lucide-react'
import { call } from './api'
import { useLang } from './lang'
import { Btn, LangPick, Logo, Note, Shell, where } from './parts'

const far = (m) => (m < 1000 ? `${Math.max(10, Math.round(m / 10) * 10)} m` : `${(m / 1000).toFixed(1)} km`)

/** The one QR code printed on every card opens this page: it cannot know the place, so the customer always confirms it. */
export default function Finder() {
  const { t, lang } = useLang()
  const nav = useNavigate()
  const [gps, setGps] = useState('idle') // idle | busy | done
  const [near, setNear] = useState([])
  const [note, setNote] = useState('')   // a key of the texts, so it follows the language
  const [q, setQ] = useState('')
  const [found, setFound] = useState(null) // null = not searched
  const [searching, setSearching] = useState(false)
  const [pick, setPick] = useState(null)
  const box = useRef(null)
  const yes = useRef(null)

  useEffect(() => { document.title = t('findTitle') }, [t])
  useEffect(() => { if (pick) yes.current?.focus() }, [pick])

  const locate = () => {
    setNote('')
    const manual = (key) => { setGps('done'); setNote(key); box.current?.focus() }
    if (!navigator.geolocation) { manual('noGps'); return }
    setGps('busy')
    navigator.geolocation.getCurrentPosition(async ({ coords }) => {
      try {
        const r = await call('/nearby', { latitude: coords.latitude, longitude: coords.longitude, accuracy: coords.accuracy })
        setNear(r.businesses)
        setGps('done')
        setNote(!r.businesses.length ? 'none' : r.accuracy_ok ? '' : 'poor')
      } catch (e) { setGps('idle'); setNote(e.code === 'too_many' ? 'tooMany' : e.code === 'network' ? 'network' : 'oops') }
    }, (e) => manual(e.code === 1 ? 'denied' : 'noGps'), { enableHighAccuracy: true, timeout: 12000, maximumAge: 30000 })
  }

  // Search while typing; an older answer never replaces a newer one
  useEffect(() => {
    const text = q.trim()
    if (text.length < 2) { setFound(null); setSearching(false); return undefined }
    let old = false
    setSearching(true)
    const id = setTimeout(() => {
      call(`/search?q=${encodeURIComponent(text)}`)
        .then((r) => { if (!old) { setFound({ q: text, list: r.businesses }); setNote('') } })
        .catch((e) => { if (!old) { setFound(null); setNote(e.code === 'too_many' ? 'tooMany' : e.code === 'network' ? 'network' : 'oops') } })
        .finally(() => { if (!old) setSearching(false) })
    }, 350)
    return () => { old = true; clearTimeout(id) }
  }, [q])

  const list = found ? found.list : near

  return (
    <Shell>
      <div className="px-5 pt-5">
        <div className="flex justify-end"><LangPick /></div>
        <h1 className="mt-8 text-[30px] font-extrabold leading-[1.15] tracking-tight text-balance">{t('findTitle')}</h1>
        <p className="mt-2.5 text-[15px] leading-relaxed text-slate-600">{t('findText')}</p>

        <Btn onClick={locate} disabled={gps === 'busy'} className="mt-7"><LocateFixed className={gps === 'busy' ? 'h-5 w-5 animate-pulse' : 'h-5 w-5'} />{gps === 'busy' ? t('locating') : t('useLocation')}</Btn>
        <p className="mt-2.5 text-center text-[13px] leading-relaxed text-muted">{t('whyLocation')}</p>

        <label className="mt-7 block">
          <span className="mb-2 block text-sm font-bold text-slate-700">{t('or')}</span>
          <span className="relative block">
            <Search className="pointer-events-none absolute left-4 top-1/2 h-5 w-5 -translate-y-1/2 text-muted" />
            <input ref={box} value={q} onChange={(e) => setQ(e.target.value)} maxLength={80} autoComplete="off" enterKeyHint="search" placeholder={t('searchPlaceholder')} className="min-h-13 w-full rounded-2xl border border-line bg-white pl-12 pr-12 text-[16px] outline-none transition placeholder:text-slate-500 focus:border-brand focus:ring-4 focus:ring-brand/10" />
            {q && <button type="button" onClick={() => { setQ(''); box.current?.focus() }} aria-label={t('no')} className="absolute right-1.5 top-1/2 grid h-10 w-10 -translate-y-1/2 place-items-center rounded-xl text-muted"><X className="h-5 w-5" /></button>}
          </span>
        </label>

        <div className="mt-5 space-y-3" aria-live="polite">
          {note && <Note tone={['network', 'oops', 'tooMany'].includes(note) ? 'bad' : 'info'}>{t(note)}</Note>}
          {(gps === 'busy' || searching) && !list.length && [0, 1, 2].map((i) => <div key={i} className="skeleton h-[76px] rounded-[1.25rem]" />)}
          {found && !found.list.length && !searching && <Note>{t('nothing', { q: found.q })}</Note>}
          {list.length > 0 && (
            <>
              <h2 className="pt-1 text-sm font-bold text-slate-700">{t(found ? 'results' : 'nearYou')}</h2>
              <ul className="overflow-hidden rounded-[1.25rem] bg-white ring-1 ring-line">
                {list.map((b) => (
                  <li key={b.slug} className="border-b border-line last:border-0">
                    <button type="button" onClick={() => setPick(b)} className="flex min-h-[76px] w-full items-center gap-3.5 px-4 py-3 text-left transition active:bg-brand-soft">
                      <Logo src={b.logo_url} name={b.name} className="h-12 w-12 shrink-0 rounded-xl ring-1 ring-line" />
                      <span className="min-w-0 flex-1">
                        <span className="block truncate font-bold">{b.name}</span>
                        <span className="block truncate text-[13px] text-muted">{[b.category?.[lang], b.area || b.city].filter(Boolean).join(' · ')}</span>
                        {b.distance_m != null && <span className="mt-0.5 block text-[13px] font-semibold text-brand">{t('away', { m: far(b.distance_m) })}</span>}
                      </span>
                      <ChevronRight className="h-5 w-5 shrink-0 text-slate-400" />
                    </button>
                  </li>
                ))}
              </ul>
            </>
          )}
        </div>
      </div>

      {pick && (
        <div role="dialog" aria-modal="true" aria-labelledby="rv-confirm" onKeyDown={(e) => e.key === 'Escape' && setPick(null)} onClick={() => setPick(null)} className="animate-fade fixed inset-0 z-50 flex items-end justify-center bg-slate-950/50 p-3 sm:items-center">
          <div onClick={(e) => e.stopPropagation()} className="animate-sheet mb-[env(safe-area-inset-bottom)] w-full max-w-md rounded-[1.5rem] bg-white p-6 text-center shadow-float">
            <h2 id="rv-confirm" className="text-sm font-bold text-muted">{t('isThis')}</h2>
            <Logo src={pick.logo_url} name={pick.name} className="mx-auto mt-4 h-20 w-20 rounded-[1.25rem] ring-1 ring-line" />
            <div className="mt-3 text-xl font-extrabold leading-snug tracking-tight">{pick.name}</div>
            {where(pick) && <div className="mt-1.5 flex items-start justify-center gap-1.5 text-sm text-slate-600"><MapPin className="mt-0.5 h-4 w-4 shrink-0" />{where(pick)}</div>}
            <button ref={yes} type="button" onClick={() => nav(`/review/${pick.slug}?s=q`)} className="mt-6 min-h-13 w-full rounded-2xl bg-brand px-5 text-[15px] font-bold text-white transition active:scale-[.98]">{t('yes')}</button>
            <Btn look="quiet" className="mt-1.5" onClick={() => setPick(null)}>{t('no')}</Btn>
          </div>
        </div>
      )}
    </Shell>
  )
}
