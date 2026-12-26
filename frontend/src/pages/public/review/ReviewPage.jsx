import { useCallback, useEffect, useRef, useState } from 'react'
import { Link, useParams, useSearchParams } from 'react-router-dom'
import { Check, Copy, ExternalLink, Frown, MapPin, Meh, PenLine, RotateCcw, Smile, Star } from 'lucide-react'
import { devUrl } from '../../../lib/image'
import { call, solve, tell, visitId } from './api'
import { useLang } from './lang'
import { Btn, cx, LangPick, LinkBtn, Logo, Note, PageLoading, Shell, where } from './parts'

const FEEL = [['good', Smile, 'bg-brand text-white ring-brand'], ['okay', Meh, 'bg-slate-600 text-white ring-slate-600'], ['bad', Frown, 'bg-rose-600 text-white ring-rose-600']]

function Stars({ value, onChange }) {
  const { t } = useLang()
  // Arrow keys move between the stars, as in any group of radio buttons
  const key = (e) => {
    const step = { ArrowRight: 1, ArrowUp: 1, ArrowLeft: -1, ArrowDown: -1 }[e.key]
    if (!step) return
    e.preventDefault()
    const n = Math.min(5, Math.max(1, (value || 0) + step))
    onChange(n)
    e.currentTarget.querySelector(`[data-n="${n}"]`)?.focus()
  }
  return (
    <div>
      <div role="radiogroup" aria-label={t('howWas')} onKeyDown={key} className="flex justify-between">
        {[1, 2, 3, 4, 5].map((n) => (
          <button key={n} type="button" role="radio" data-n={n} aria-checked={value === n} aria-label={t('starOf', { n })} tabIndex={(value || 1) === n ? 0 : -1} onClick={() => onChange(n)} className="grid h-14 w-14 place-items-center rounded-2xl transition active:scale-90">
            <Star key={n <= value ? `on${value}` : 'off'} style={n <= value ? { animationDelay: `${(n - 1) * 45}ms` } : undefined} strokeWidth={1.6} className={cx('h-11 w-11', n <= value ? 'animate-star fill-accent text-accent' : 'fill-white text-slate-400')} />
          </button>
        ))}
      </div>
      <p aria-live="polite" className={cx('mt-2 text-center text-[15px] font-bold', value ? 'text-ink' : 'text-muted')}>{value ? t(`s${value}`) : t('tapStar')}</p>
    </div>
  )
}

/** One business's review page (/review/hotel-atithi, or /nfc/<card> after a tap). The Google button is the same for every rating. */
export default function ReviewPage() {
  const { slug, token } = useParams()
  const [params] = useSearchParams()
  const { t, lang, offer } = useLang()
  const source = params.get('s') || ''
  const path = token ? `/nfc/${encodeURIComponent(token)}?v=${visitId()}` : `/business/${encodeURIComponent(slug)}?s=${encodeURIComponent(source)}&v=${visitId()}`

  const [page, setPage] = useState(null)
  const [error, setError] = useState('')
  const [rating, setRating] = useState(0) // never chosen for the customer
  const [feel, setFeel] = useState({})
  const [words, setWords] = useState('')
  const [draft, setDraft] = useState(null) // the AI's text once there is one; edited by the customer
  const [busy, setBusy] = useState(false)
  const [note, setNote] = useState('')
  const [copied, setCopied] = useState(false)
  const [manual, setManual] = useState(false)
  const puzzle = useRef(null)
  const wordsBox = useRef(null)
  const draftBox = useRef(null)

  const load = useCallback(async () => {
    const d = await call(path)
    const pass = d.session
    puzzle.current = { pass, answer: null } // first: solve() stops as soon as this is no longer the current pass
    if (d.ai.available) puzzle.current.answer = solve(pass, d.puzzle_bits, () => puzzle.current?.pass !== pass).catch(() => null) // worked out quietly while the customer reads
    return d
  }, [path])
  const open = useCallback(() => {
    setError('')
    load().then((d) => {
      setPage(d)
      offer(d.business.languages, d.business.default_language)
      document.title = d.business.name
    }).catch((e) => setError(e.code))
  }, [load, offer])
  useEffect(() => { open() }, [open])

  if (error) {
    const known = ['card_unknown', 'card_unassigned', 'card_inactive', 'business_unknown', 'business_unavailable'].includes(error)
    return (
      <Shell>
        <div className="grid min-h-[70dvh] place-items-center px-6 text-center">
          <div className="w-full max-w-xs">
            <MapPin className="mx-auto h-10 w-10 text-brand" strokeWidth={1.8} />
            <h1 className="mt-4 text-xl font-extrabold leading-snug text-balance">{t(known ? error : error === 'network' ? 'network' : error === 'too_many' ? 'tooMany' : 'oops')}</h1>
            {known ? <Link to="/review" className="mt-6 flex min-h-13 items-center justify-center rounded-2xl bg-brand px-5 font-bold text-white">{t('findIt')}</Link> : <Btn className="mt-6" onClick={open}>{t('retry')}</Btn>}
          </div>
        </div>
      </Shell>
    )
  }
  if (!page) return <Shell><PageLoading /></Shell>

  const { business: b, aspects, ai } = page
  const text = (draft ?? words).trim()
  const hasDetails = words.trim().length >= 3 || Object.keys(feel).length > 0

  const write = async () => {
    if (busy) return
    setNote('')
    if (!rating) { setNote('needStar'); return }
    if (!hasDetails) { setNote('needMore'); wordsBox.current?.focus(); return }
    setBusy(true)
    setCopied(false)
    const ask = async () => call(`/business/${b.slug}/draft`, {
      session: puzzle.current.pass, answer: (await puzzle.current.answer) ?? '', rating, language: lang, feedback: words.trim(),
      aspects: Object.entries(feel).map(([key, sentiment]) => ({ key, sentiment })),
    }, { timeout: 60000 })
    try {
      let r
      try { r = await ask() } catch (e) {
        if (e.code !== 'session') throw e
        await load() // the page was open for hours: get a fresh pass and try once more
        r = await ask()
      }
      setDraft(r.text)
      setTimeout(() => draftBox.current?.scrollIntoView({ block: 'center', behavior: 'smooth' }), 60)
    } catch (e) {
      // Whatever happened, the customer's own words stay and can be posted as they are
      setNote(e.code === 'session_limit' ? 'limit' : e.code === 'too_many' || e.code === 'duplicate' ? 'tooMany' : e.code === 'network' ? 'network' : 'aiDown')
    } finally { setBusy(false) }
  }

  const copy = async () => {
    if (!text) return
    setManual(false)
    try {
      await navigator.clipboard.writeText(text)
      setCopied(true)
      setTimeout(() => setCopied(false), 2500)
    } catch {
      const box = draft === null ? wordsBox.current : draftBox.current // old browser or permission refused: select it for them
      box?.focus()
      box?.setSelectionRange(0, box.value.length)
      setManual(true)
    }
    tell(b.slug, 'copy', page.session)
  }

  const field = 'w-full resize-none rounded-2xl border border-line bg-white px-4 py-3.5 text-[16px] leading-relaxed outline-none transition placeholder:text-slate-500 focus:border-brand focus:ring-4 focus:ring-brand/10'

  return (
    <Shell>
      <header>
        <div className="relative h-40 overflow-hidden bg-brand sm:mt-4 sm:rounded-[1.5rem]">
          {b.cover_url && <img src={devUrl(b.cover_url)} alt="" decoding="async" fetchPriority="high" className="h-full w-full object-cover" />}
          <LangPick only={b.languages} className="absolute right-3 top-[max(0.75rem,env(safe-area-inset-top))]" />
        </div>
        <div className="relative -mt-9 px-5">
          <Logo src={b.logo_url} name={b.name} className="h-[72px] w-[72px] rounded-[1.25rem] ring-4 ring-canvas" />
          <h1 className="mt-3 text-[26px] font-extrabold leading-tight tracking-tight text-balance">{b.name}</h1>
          <p className="mt-1 text-sm leading-relaxed text-slate-600">{[b.category?.[lang], where(b)].filter(Boolean).join(' · ')}</p>
        </div>
      </header>

      <div className="mt-7 space-y-8 px-5">
        <section>
          <h2 className="mb-3 text-lg font-extrabold tracking-tight">{t('howWas')}</h2>
          <Stars value={rating} onChange={(n) => { setRating(n); setNote('') }} />
        </section>

        {rating > 0 && (
          <section className="animate-pop">
            <h2 className="text-lg font-extrabold tracking-tight">{t('details')}</h2>
            <p className="mt-0.5 text-sm text-muted">{t('detailsHint')}</p>
            <ul className="mt-3 overflow-hidden rounded-[1.25rem] bg-white ring-1 ring-line">
              {aspects.map((a) => (
                <li key={a.key} className="flex items-center justify-between gap-3 border-b border-line py-2 pl-4 pr-2.5 last:border-0">
                  <span id={`rv-${a.key}`} className="min-w-0 text-[15px] font-semibold">{a[lang]}</span>
                  <span role="group" aria-labelledby={`rv-${a.key}`} className="flex shrink-0 gap-1.5">
                    {FEEL.map(([k, Icon, on]) => (
                      <button key={k} type="button" aria-pressed={feel[a.key] === k} aria-label={t(k)} title={t(k)} onClick={() => { setNote(''); setFeel(({ [a.key]: was, ...rest }) => (was === k ? rest : { ...rest, [a.key]: k })) }} className={cx('grid h-11 w-11 place-items-center rounded-full ring-1 transition active:scale-90', feel[a.key] === k ? on : 'bg-white text-slate-500 ring-line')}>
                        <Icon className="h-[22px] w-[22px]" strokeWidth={1.9} />
                      </button>
                    ))}
                  </span>
                </li>
              ))}
            </ul>
          </section>
        )}

        {rating > 0 && (
          <section className="animate-pop">
            <label htmlFor="rv-words" className="text-lg font-extrabold tracking-tight">{t('words')}</label>
            <p className="mb-3 mt-0.5 text-sm text-muted">{t('wordsHint')}</p>
            <textarea id="rv-words" ref={wordsBox} rows={4} maxLength={ai.max_chars} value={words} onChange={(e) => { setWords(e.target.value); setNote('') }} placeholder={t('wordsPlaceholder')} className={field} />
            {ai.available && (
              <>
                <Btn onClick={write} disabled={busy} look={draft === null ? 'main' : 'line'} className="mt-3">
                  {draft === null ? <PenLine className={cx('h-5 w-5', busy && 'animate-pulse')} /> : <RotateCcw className={cx('h-5 w-5', busy && 'animate-spin')} />}
                  {busy ? t('drafting') : t(draft === null ? 'draft' : 'again')}
                </Btn>
                <p className="mt-2 text-center text-[13px] leading-relaxed text-muted">{t('draftNote')}</p>
              </>
            )}
            {note && <div className="mt-3"><Note tone={note === 'network' ? 'bad' : 'info'}>{t(note)}</Note></div>}
          </section>
        )}

        {busy && draft === null && <div aria-hidden="true" className="space-y-2.5 rounded-[1.25rem] bg-white p-5 ring-1 ring-line"><div className="skeleton h-4 rounded" /><div className="skeleton h-4 rounded" /><div className="skeleton h-4 w-3/5 rounded" /></div>}

        {draft !== null && (
          <section className="animate-pop">
            <label htmlFor="rv-draft" className="text-lg font-extrabold tracking-tight">{t('yourReview')}</label>
            <p className="mb-3 mt-0.5 text-sm text-muted">{t('editHint')}</p>
            <textarea id="rv-draft" ref={draftBox} rows={6} maxLength={4000} value={draft} onChange={(e) => { setDraft(e.target.value); setCopied(false) }} className={field} />
            {words.trim() && <Btn look="quiet" className="mt-1" onClick={() => { setDraft(null); setCopied(false) }}>{t('useMine')}</Btn>}
          </section>
        )}

        <section className="rounded-[1.5rem] bg-white p-5 ring-1 ring-line">
          <h2 className="text-lg font-extrabold tracking-tight">{t('post')}</h2>
          <p className="mt-1 text-sm leading-relaxed text-slate-600">{page.google_review_url ? t(text ? 'postHint' : 'postEmpty') : t('noGoogle')}</p>
          <div className="mt-4 space-y-2.5">
            {text && <Btn look={copied ? 'line' : 'main'} onClick={copy}>{copied ? <Check className="h-5 w-5 text-brand" /> : <Copy className="h-5 w-5" />}<span aria-live="polite">{t(copied ? 'copied' : 'copy')}</span></Btn>}
            {manual && <Note>{t('copyManual')}</Note>}
            {page.google_review_url && <LinkBtn look={text && !copied ? 'line' : 'main'} href={page.google_review_url} target="_blank" rel="noopener noreferrer" onClick={() => tell(b.slug, 'google_click', page.session)}><ExternalLink className="h-5 w-5" />{t('open')}</LinkBtn>}
          </div>
        </section>
      </div>
    </Shell>
  )
}
