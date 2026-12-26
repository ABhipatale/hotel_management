import { useEffect, useState } from 'react'
import { Link } from 'react-router-dom'
import { ExternalLink, LocateFixed, Nfc } from 'lucide-react'
import { api } from '../../lib/api'
import { useApi } from '../../lib/useApi'
import { devUrl } from '../../lib/image'
import { dateOnly, num } from '../../lib/format'
import { useAuth } from '../../context/AuthContext'
import { useToast } from '../../context/ToastContext'
import { LANGS, useI18n } from '../../i18n'
import ImagePicker from '../../components/ImagePicker'
import { Badge, Button, Card, ErrorNote, Input, PageHeader, Select, Spinner, Switch } from '../../components/ui'
import { AI_BLOCK, cardTone, CopyButton, herePosition, QrDownload, QuotaBar, VisitChart } from '../../components/reviews/shared'

const FIELDS = ['is_enabled', 'category', 'area', 'latitude', 'longitude', 'google_review_url', 'bill_qr_enabled', 'bill_qr_language']

/** Business owner: their public review page, its QR code, the NFC cards they were given, and the numbers. */
export default function Reviews() {
  const { t, lang } = useI18n()
  const toast = useToast()
  const { refresh, company } = useAuth()
  const { data: d, error, setData } = useApi('/reviews')
  const [group, setGroup] = useState('day')
  const { data: stats } = useApi('/reviews/analytics', { params: { group } })
  const [f, setF] = useState(null)
  const [cover, setCover] = useState(null)
  const [dropCover, setDropCover] = useState(false)
  const [busy, setBusy] = useState('')

  useEffect(() => { if (d) setF(d.settings) }, [d])
  if (error) return <ErrorNote>{error}</ErrorNote>
  if (!d || !f) return <Spinner />
  const set = (k) => (e) => setF({ ...f, [k]: e?.target ? e.target.value : e })

  const save = async (e) => {
    e.preventDefault()
    setBusy('save')
    try {
      const fd = new FormData()
      FIELDS.forEach((k) => fd.append(k, typeof f[k] === 'boolean' ? (f[k] ? '1' : '0') : f[k] ?? ''))
      f.languages.forEach((l) => fd.append('languages[]', l))
      if (cover) fd.append('cover', cover)
      else if (dropCover) fd.append('remove_cover', '1')
      const r = await api.post('/reviews', fd)
      setData(r.data); setCover(null); setDropCover(false)
      toast.success('Saved')
      refresh().catch(() => {}) // the bill QR switch is part of the session (offline bills)
    } catch (x) { toast.error(x) } finally { setBusy('') }
  }
  const here = async () => {
    setBusy('here')
    try { const c = await herePosition(); setF((x) => ({ ...x, latitude: c.latitude.toFixed(6), longitude: c.longitude.toFixed(6) })); if (c.accuracy > 100) toast.error('This location is not exact. Check it on Google Maps.') } catch (x) { toast.error(x.message) } finally { setBusy('') }
  }
  const toggleLang = (c) => { const next = f.languages.includes(c) ? f.languages.filter((x) => x !== c) : [...f.languages, c]; if (next.length) setF({ ...f, languages: next }) }
  const todo = [!d.settings.is_enabled && 'Switch on your review page.', !d.settings.google_review_url && 'Add your Google review link.', d.settings.latitude === null && 'Add your location, so customers who scan a review card find you.'].filter(Boolean)

  return (
    <>
      <PageHeader title="Google Reviews" sub="Your review page, QR code and NFC cards" actions={d.page_open && <a href={d.review_url} target="_blank" rel="noopener" className="inline-flex min-h-11 items-center gap-2 rounded-2xl bg-white px-4 text-sm font-semibold ring-1 ring-line"><ExternalLink className="h-4 w-4" />{t('Open my page')}</a>} />
      {todo.length > 0 && <div className="mb-5 rounded-2xl bg-accent-soft px-4 py-3 text-sm"><b>{t('To finish the setup')}</b><ul className="mt-1 list-disc pl-5">{todo.map((x) => <li key={x}>{t(x)}</li>)}</ul></div>}

      <div className="grid items-start gap-5 lg:grid-cols-2">
        <Card>
          <form onSubmit={save} className="space-y-4">
            <Switch label="Review page is open" hint="Customers can open your page from a card, QR code or link." checked={f.is_enabled} onChange={set('is_enabled')} />
            <Input label="Google review link" type="url" inputMode="url" placeholder="https://g.page/r/.../review" value={f.google_review_url || ''} onChange={set('google_review_url')} />
            <details className="rounded-2xl bg-slate-50 px-4 py-3 text-sm">
              <summary className="cursor-pointer font-semibold">{t('Where do I find this link?')}</summary>
              <ol className="mt-2 list-decimal space-y-1 pl-5 text-slate-600">
                <li>{t('On a computer, sign in to Google and search for your business name.')}</li>
                <li>{t('In your Business Profile choose Read reviews, then Get more reviews.')}</li>
                <li>{t('Press Copy next to the review link and paste it here. Save, then test it from your page.')}</li>
              </ol>
            </details>
            <div className="grid gap-4 sm:grid-cols-2">
              <Select label="Type of business" value={f.category} onChange={set('category')}>{d.types.map((x) => <option key={x.key} value={x.key}>{x[lang]}</option>)}</Select>
              <Input label="Area" placeholder="e.g. Station Road" maxLength={80} value={f.area || ''} onChange={set('area')} />
            </div>
            <div>
              <div className="grid grid-cols-2 gap-3">
                <Input label="Latitude" type="number" step="any" min={-90} max={90} value={f.latitude ?? ''} onChange={set('latitude')} />
                <Input label="Longitude" type="number" step="any" min={-180} max={180} value={f.longitude ?? ''} onChange={set('longitude')} />
              </div>
              <div className="mt-2 flex flex-wrap items-center gap-3">
                <Button type="button" variant="soft" size="sm" loading={busy === 'here'} onClick={here}><LocateFixed className="h-4 w-4" />{t('I am at my business now')}</Button>
                {f.latitude && f.longitude && <a className="text-sm font-semibold text-brand underline-offset-2 hover:underline" target="_blank" rel="noopener" href={`https://www.google.com/maps?q=${f.latitude},${f.longitude}`}>{t('Check on the map')}</a>}
              </div>
            </div>
            <div>
              <div className="mb-1.5 text-[13px] font-semibold text-slate-700">{t('Languages for customers')}</div>
              <div className="flex flex-wrap gap-2">{LANGS.map((l) => <button key={l.code} type="button" aria-pressed={f.languages.includes(l.code)} onClick={() => toggleLang(l.code)} className={`min-h-11 rounded-full px-4 text-sm font-semibold ring-1 transition ${f.languages.includes(l.code) ? 'bg-brand text-white ring-brand' : 'bg-white text-slate-600 ring-line'}`}>{l.label}</button>)}</div>
            </div>
            <ImagePicker label="Cover photo" hint="Optional wide photo at the top of the page." current={dropCover ? null : devUrl(d.settings.cover_url || '') || null} file={cover} onChange={(x) => { setCover(x); setDropCover(false) }} onRemove={d.settings.cover_url && !dropCover ? () => setDropCover(true) : undefined} />
            <p className="text-xs text-muted">{t('Name, logo and address come from your company details.')} <Link to="/app/settings" className="font-bold text-brand">{t('Change them in Settings')}</Link></p>
            <Switch label="Review QR on bills" hint="Prints a small QR code above the thank-you line. Not printed next to a UPI payment QR." checked={f.bill_qr_enabled} onChange={set('bill_qr_enabled')} />
            {f.bill_qr_enabled && <Select label="Language of the invitation on the bill" value={f.bill_qr_language} onChange={set('bill_qr_language')} hint="The Fast text bill can only print English."><option value="auto">{t('Same as the bill')}</option>{LANGS.map((l) => <option key={l.code} value={l.code}>{l.label}</option>)}</Select>}
            <Button type="submit" className="w-full" loading={busy === 'save'}>Save</Button>
          </form>
        </Card>

        <div className="space-y-5">
          <Card>
            <h3 className="mb-3 font-semibold">{t('Your review QR code')}</h3>
            <QrDownload url={d.qr_url} name={`review-${company?.slug || 'qr'}`} />
            <p className="mt-3 break-all rounded-xl bg-slate-50 px-3 py-2 text-center text-sm">{d.review_url}</p>
            <div className="mt-3 flex justify-center"><CopyButton text={d.review_url} /></div>
          </Card>
          <Card>
            <h3 className="mb-3 font-semibold">{t('AI review assistant')}</h3>
            {d.ai.blocked_by && <p className="mb-3 rounded-xl bg-slate-50 px-3 py-2 text-sm">{t(AI_BLOCK[d.ai.blocked_by])} {t('Customers can still write a review and open Google.')}</p>}
            {d.features.ai_assistant && <div className="space-y-3"><QuotaBar label="Today" q={d.ai.usage.daily} /><QuotaBar label="This month" q={d.ai.usage.monthly} /></div>}
            {d.feature_ends?.ai_assistant && <p className="mt-3 text-xs text-muted">{t('Runs until {d}', { d: dateOnly(d.feature_ends.ai_assistant) })}</p>}
          </Card>
          <Card>
            <h3 className="mb-3 font-semibold">{t('Your NFC cards')}</h3>
            {d.cards.length ? d.cards.map((c) => (
              <div key={c.id} className="flex items-center gap-3 border-b border-line py-2.5 text-sm last:border-0"><Nfc className="h-5 w-5 shrink-0 text-brand" /><span className="min-w-0 flex-1 truncate"><b>{c.code}</b>{c.label && <span className="text-muted"> · {c.label}</span>}</span><Badge tone={cardTone[c.status]}>{c.status}</Badge></div>
            )) : <p className="text-sm text-muted">{t('No cards yet. Contact support to order NFC review cards.')}</p>}
          </Card>
        </div>
      </div>

      {stats && (
        <div className="mt-5 space-y-5">
          <VisitChart data={stats} group={stats.group} onGroup={stats.advanced ? setGroup : undefined} />
          <p className="text-xs text-muted">{t('A tap on the Google link does not mean that a review was posted. Google does not tell us that.')}</p>
          {stats.advanced && (
            <div className="grid gap-5 md:grid-cols-2">
              <Card><h3 className="mb-2 font-semibold">{t('Where visitors come from')}</h3>{Object.entries({ nfc: 'NFC card', qr: 'QR on the card', bill: 'QR on the bill', business: 'Your own QR code', link: 'Shared link' }).map(([k, n]) => <div key={k} className="flex justify-between border-b border-line py-2 text-sm last:border-0"><span>{t(n)}</span><b className="tabular">{num(stats.advanced.channels[k])}</b></div>)}</Card>
              <Card><h3 className="mb-2 font-semibold">{t('Visits per card')}</h3>{stats.advanced.cards.length ? stats.advanced.cards.map((c) => <div key={c.code} className="flex justify-between border-b border-line py-2 text-sm last:border-0"><span>{c.code}{c.label ? ` · ${c.label}` : ''}</span><b className="tabular">{num(c.visits)}</b></div>) : <p className="text-sm text-muted">{t('Nothing here yet')}</p>}</Card>
            </div>
          )}
        </div>
      )}
    </>
  )
}
