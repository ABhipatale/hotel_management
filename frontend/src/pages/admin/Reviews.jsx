import { useState } from 'react'
import { useSearchParams } from 'react-router-dom'
import { BadgeCheck, Building2, ExternalLink, MousePointerClick, Nfc, Plus, QrCode, Search, Sparkles } from 'lucide-react'
import { api } from '../../lib/api'
import { useApi } from '../../lib/useApi'
import { ago, dateOnly, dt, num } from '../../lib/format'
import { useConfirm } from '../../context/ConfirmContext'
import { useToast } from '../../context/ToastContext'
import { Badge, Button, Card, Chips, ErrorNote, Input, ListSkeleton, Modal, PageHeader, Select, Spinner, Stat, Switch, Table } from '../../components/ui'
import { AI_BLOCK, AI_ERROR, cardTone, CopyButton, FEATURE_NAMES, herePosition, QrDownload, QuotaBar, saveFile, VisitChart } from '../../components/reviews/shared'
import BusinessTypes from '../../components/reviews/BusinessTypes'

const U = '/admin/reviews'
const TABS = [['overview', 'Overview'], ['businesses', 'Businesses'], ['cards', 'NFC cards'], ['ai', 'AI'], ['settings', 'Settings & prices']]
const STATUSES = ['unassigned', 'active', 'inactive', 'lost', 'damaged', 'replaced']
const usd = (n) => `$${Number(n || 0).toFixed(Number(n) && n < 1 ? 4 : 2)}`
const orNull = (v) => (v === '' || v === null || v === undefined ? null : Number(v))

/** Platform admin: NFC cards, review pages, AI and prices for every company. */
export default function Reviews() {
  const [q, setQ] = useSearchParams()
  const tab = TABS.some(([k]) => k === q.get('tab')) ? q.get('tab') : 'overview'
  const Tab = { overview: Overview, businesses: Businesses, cards: Cards, ai: Ai, settings: SettingsTab }[tab]
  return (
    <>
      <PageHeader title="NFC & AI Reviews" sub="Review cards, QR codes and the AI review assistant" />
      <Chips value={tab} onChange={(k) => setQ({ tab: k }, { replace: true })} items={TABS} />
      <Tab go={(k, extra) => setQ({ tab: k, ...extra })} q={q} />
    </>
  )
}

/** Runs a change, shows the result, never lets the same button run twice. */
function useAction() {
  const toast = useToast()
  const [busy, setBusy] = useState('')
  const run = async (key, fn, ok = 'Saved') => {
    setBusy(key)
    try { const r = await fn(); if (ok) toast.success(ok); return r?.data ?? true } catch (e) { toast.error(e); return null } finally { setBusy('') }
  }
  return [busy, run]
}

/* ───────────────────────── Overview ───────────────────────── */
const EVENT = { visit: 'Page opened', google_click: 'Google link opened', copy: 'Review copied', 'super.nfc.generate': 'Cards generated', 'super.nfc.assign': 'Card assigned', 'super.nfc.unassign': 'Card taken back', 'super.nfc.status': 'Card status changed', 'super.nfc.export': 'Card list exported', 'super.reviews.settings': 'Settings changed', 'super.reviews.price': 'Price changed', 'super.reviews.provider': 'AI provider changed', 'super.reviews.business': 'Business settings changed', 'super.reviews.feature': 'Business feature changed' }

function Overview({ go }) {
  const [group, setGroup] = useState('day')
  const { data: d, error } = useApi(`${U}/overview`, { params: { group }, poll: 60000 })
  if (error) return <ErrorNote>{error}</ErrorNote>
  if (!d) return <Spinner />
  const a = d.analytics
  return (
    <div className="space-y-5">
      {!d.ai_on && <ErrorNote>AI is switched off for the whole platform. NFC cards and QR codes keep working.</ErrorNote>}
      <div className="grid grid-cols-2 gap-3 md:grid-cols-3 xl:grid-cols-6">
        <Stat icon={Building2} label="Review pages open" value={num(d.businesses.review_pages)} sub={`${num(d.businesses.active)} active of ${num(d.businesses.total)} companies`} />
        <Stat icon={Nfc} label="NFC cards" value={num(d.cards.total)} sub={`${num(d.cards.active)} active · ${num(d.cards.unassigned)} free`} />
        <Stat icon={BadgeCheck} label="NFC taps today" value={num(a.today.nfc)} />
        <Stat icon={QrCode} label="QR visits today" value={num(a.today.qr)} tone="sky" />
        <Stat icon={MousePointerClick} label="Google link taps today" value={num(a.today.clicks)} tone="amber" sub="Not the same as posted reviews" />
        <Stat icon={Sparkles} label="AI drafts today" value={num(a.today.drafts)} tone="rose" />
      </div>
      <VisitChart data={a} group={group} onGroup={setGroup} />
      <div className="grid items-start gap-5 lg:grid-cols-2">
        <Card className="space-y-4">
          <h3 className="font-semibold">AI use counted by ABill</h3>
          <QuotaBar label="Today" q={d.quota.daily} /><QuotaBar label="This month" q={d.quota.monthly} />
          <dl className="grid grid-cols-3 gap-2 text-sm">
            {[['Requests', num(d.ai_month.requests)], ['Failed', num(d.ai_month.failed)], ['Estimated cost', usd(d.ai_month.cost_usd)]].map(([k, v]) => <div key={k} className="rounded-xl bg-slate-50 p-3"><dt className="text-xs text-muted">{k}</dt><dd className="tabular font-bold">{v}</dd></div>)}
          </dl>
          <p className="text-xs text-muted">This month, all companies. Google&apos;s own limits are only shown in AI Studio.</p>
          {d.businesses_near_limit.length > 0 && <div><b className="text-sm">Close to their daily AI limit</b>{d.businesses_near_limit.map((b) => <button key={b.id} type="button" onClick={() => go('businesses', { id: b.id })} className="flex min-h-11 w-full items-center justify-between border-b border-line text-left text-sm last:border-0"><span className="text-brand">{b.name}</span><span className="tabular">{b.daily.used} / {b.daily.limit}</span></button>)}</div>}
        </Card>
        <Card>
          <h3 className="mb-2 font-semibold">Recent activity</h3>
          {d.recent.length ? d.recent.map((r, i) => <div key={i} className="flex justify-between gap-3 border-b border-line py-2 text-sm last:border-0"><span className="min-w-0 truncate"><b>{EVENT[r.what] || r.what}</b>{r.company && ` · ${r.company}`}{r.channel && <span className="text-muted"> · {String(r.channel).toUpperCase()}</span>}</span><span className="shrink-0 text-xs text-muted">{ago(r.at)}</span></div>) : <p className="text-sm text-muted">Nothing yet. Generate cards, assign one to a company and tap it.</p>}
        </Card>
      </div>
    </div>
  )
}

/* ───────────────────────── Businesses ───────────────────────── */
function Pager({ d, onPage }) {
  return d.last_page > 1 && <div className="mt-4 flex items-center justify-center gap-3 text-sm"><Button variant="secondary" size="sm" disabled={d.current_page <= 1} onClick={() => onPage(d.current_page - 1)}>Previous</Button><span className="tabular">{d.current_page} / {d.last_page}</span><Button variant="secondary" size="sm" disabled={d.current_page >= d.last_page} onClick={() => onPage(d.current_page + 1)}>Next</Button></div>
}

function Businesses({ go, q }) {
  const [f, setF] = useState({ search: '', enabled: '', page: 1 })
  const { data: d, error, reload } = useApi(`${U}/businesses`, { params: f })
  const id = q.get('id')
  return (
    <>
      <div className="mb-4 grid gap-3 sm:grid-cols-[1fr_200px]">
        <Input icon={Search} aria-label="Search" placeholder="Name, code or city" value={f.search} onChange={(e) => setF({ ...f, search: e.target.value, page: 1 })} />
        <Select aria-label="Filter" value={f.enabled} onChange={(e) => setF({ ...f, enabled: e.target.value, page: 1 })}><option value="">All companies</option><option value="1">Review page on</option><option value="0">Review page off</option></Select>
      </div>
      <ErrorNote>{error}</ErrorNote>
      {!d ? !error && <ListSkeleton /> : (
        <>
          <Table rows={d.data} empty="No company found" columns={[
            { header: 'Business', render: (c) => <span><b>{c.name}</b><span className="block text-xs text-muted">{[c.uid, c.city].filter(Boolean).join(' · ')}</span></span> },
            { header: 'Review page', render: (c) => <Badge tone={c.page_open ? 'green' : c.settings.is_enabled ? 'red' : 'slate'}>{c.page_open ? 'Open' : c.settings.is_enabled ? 'Blocked' : 'Off'}</Badge> },
            { header: 'Google link', render: (c) => (c.settings.google_review_url ? 'Added' : <span className="text-rose-700">Missing</span>) },
            { header: 'AI', render: (c) => (c.ai_blocked_by ? <span className="text-muted">Off</span> : 'On') },
            { header: 'Cards', render: (c) => num(c.cards) },
            { header: '', render: (c) => <Button variant="secondary" size="sm" onClick={() => go('businesses', { id: c.id })}>Manage</Button> },
          ]} />
          <Pager d={d} onPage={(page) => setF({ ...f, page })} />
        </>
      )}
      {id && <Business key={id} id={id} onClose={() => { go('businesses'); reload() }} />}
    </>
  )
}

function Business({ id, onClose }) {
  const { data: b, error, setData } = useApi(`${U}/businesses/${id}`)
  const { data: s } = useApi(`${U}/settings`)
  return (
    <Modal open wide onClose={onClose} title={b?.name || 'Business'}>
      <ErrorNote>{error}</ErrorNote>
      {!b || !s ? !error && <ListSkeleton /> : <BusinessForm b={b} types={s.settings.business_types} onSaved={setData} />}
    </Modal>
  )
}

function BusinessForm({ b, types, onSaved }) {
  const toast = useToast()
  const [f, setF] = useState(b.settings)
  const [feature, setFeature] = useState(null)
  const [busy, run] = useAction()
  const set = (k) => (e) => setF({ ...f, [k]: e?.target ? e.target.value : e })
  const save = async (e) => {
    e.preventDefault()
    const { bill_qr_enabled: _, ...x } = f
    const r = await run('save', () => api.put(`${U}/businesses/${b.id}`, { ...x, latitude: orNull(x.latitude), longitude: orNull(x.longitude), ai_daily_limit: orNull(x.ai_daily_limit), ai_monthly_limit: orNull(x.ai_monthly_limit) }))
    if (r) { onSaved(r); setF(r.settings) }
  }
  return (
    <div className="space-y-6">
      <div className="flex flex-wrap items-center gap-2 text-sm"><span className="min-w-0 flex-1 break-all rounded-xl bg-slate-50 px-3 py-2">{b.review_url}</span><CopyButton text={b.review_url} />{b.page_open && <a href={b.review_url} target="_blank" rel="noopener" className="grid h-11 w-11 place-items-center rounded-2xl ring-1 ring-line" aria-label="Open the page"><ExternalLink className="h-4 w-4" /></a>}</div>
      <form onSubmit={save}>
        <Switch label="Review page is open" checked={f.is_enabled} onChange={set('is_enabled')} />
        <Input label="Google review link" type="url" placeholder="https://g.page/r/.../review" value={f.google_review_url || ''} onChange={set('google_review_url')} />
        <div className="grid gap-4 sm:grid-cols-2">
          <Select label="Type of business" value={f.category} onChange={set('category')}>{types.map((x) => <option key={x.key} value={x.key}>{x.en}</option>)}</Select>
          <Input label="Area" maxLength={80} value={f.area || ''} onChange={set('area')} />
          <Input label="Latitude" type="number" step="any" min={-90} max={90} value={f.latitude ?? ''} onChange={set('latitude')} />
          <Input label="Longitude" type="number" step="any" min={-180} max={180} value={f.longitude ?? ''} onChange={set('longitude')} />
        </div>
        <Button type="button" variant="soft" size="sm" onClick={() => herePosition().then((c) => setF((x) => ({ ...x, latitude: c.latitude.toFixed(6), longitude: c.longitude.toFixed(6) })), (e) => toast.error(e.message))}>I am at this business now</Button>
        <Switch label="AI review assistant" hint={b.ai_blocked_by ? AI_BLOCK[b.ai_blocked_by] : 'Customers can ask for a draft.'} checked={f.ai_enabled} onChange={set('ai_enabled')} />
        <div className="grid gap-4 sm:grid-cols-2">
          <Input label="AI drafts per day" type="number" min={0} placeholder="Platform default" value={f.ai_daily_limit ?? ''} onChange={set('ai_daily_limit')} />
          <Input label="AI drafts per month" type="number" min={0} placeholder="Platform default" value={f.ai_monthly_limit ?? ''} onChange={set('ai_monthly_limit')} />
        </div>
        <Button type="submit" className="w-full" loading={busy === 'save'}>Save</Button>
      </form>
      <details className="rounded-2xl bg-slate-50 px-4 py-3"><summary className="cursor-pointer text-sm font-semibold">QR code of this business</summary><div className="pt-4"><QrDownload url={`${b.review_url}?s=o`} name={`review-${b.slug}`} /></div></details>
      <div className="space-y-3"><QuotaBar label="AI drafts today" q={b.ai_usage.daily} /><QuotaBar label="AI drafts this month" q={b.ai_usage.monthly} /></div>
      <div>
        <h4 className="mb-1 font-bold">Features</h4>
        {b.features.map((x) => (
          <div key={x.key} className="flex items-center gap-3 border-b border-line py-2.5 text-sm last:border-0">
            <span className="min-w-0 flex-1"><b>{FEATURE_NAMES[x.key]}</b><span className="block text-xs text-muted">{x.is_included && !x.grant ? 'Included for everyone' : x.grant ? `${x.grant.is_active ? 'Given' : 'Switched off'}${x.grant.ends_at ? ` until ${dateOnly(x.grant.ends_at)}` : ''}${x.key === 'extra_cards' ? ` · ${x.grant.quantity} cards` : ''}` : 'Not included'}</span></span>
            <Badge tone={x.on ? 'green' : 'slate'}>{x.on ? 'On' : 'Off'}</Badge>
            <Button type="button" variant="secondary" size="sm" onClick={() => setFeature(x)}>Change</Button>
          </div>
        ))}
      </div>
      <div>
        <h4 className="mb-1 font-bold">NFC cards <span className="font-normal text-muted">({b.card_list.length}{b.card_limit === null ? '' : ` of ${b.card_limit}`})</span></h4>
        {b.card_list.length ? <div className="flex flex-wrap gap-2">{b.card_list.map((c) => <Badge key={c.id} tone={cardTone[c.status]}>{`${c.code} · ${c.status}`}</Badge>)}</div> : <p className="text-sm text-muted">No cards. Assign one under NFC cards.</p>}
      </div>
      {feature && <Grant key={feature.key} b={b} f={feature} onClose={() => setFeature(null)} onSaved={(r) => { onSaved(r); setFeature(null) }} />}
    </div>
  )
}

/** Switch one feature on or off for a company, and note the money collected for it. */
function Grant({ b, f, onClose, onSaved }) {
  const [x, setX] = useState({ is_active: !f.on, billing_cycle: f.grant?.billing_cycle || 'monthly', ends_at: f.grant?.ends_at ? new Date(f.grant.ends_at).toLocaleDateString('en-CA', { timeZone: 'Asia/Kolkata' }) : '', quantity: f.grant?.quantity || 1, amount: '', method: 'upi' })
  const [busy, run] = useAction()
  const set = (k) => (e) => setX({ ...x, [k]: e?.target ? e.target.value : e })
  const save = async (e) => {
    e.preventDefault()
    const r = await run('g', () => api.put(`${U}/businesses/${b.id}/features/${f.key}`, {
      is_active: x.is_active, billing_cycle: x.billing_cycle, ends_at: x.ends_at || null, quantity: Number(x.quantity) || 1,
      ...(x.is_active && Number(x.amount) > 0 ? { payment: { amount: Number(x.amount), method: x.method } } : {}),
    }))
    if (r) onSaved(r)
  }
  const price = { once: f.price_once, monthly: f.price_monthly, yearly: f.price_yearly }[x.billing_cycle]
  return (
    <Modal open onClose={onClose} title={`${FEATURE_NAMES[f.key]}: ${b.name}`}>
      <form onSubmit={save}>
        <Switch label="Switched on" checked={x.is_active} onChange={set('is_active')} />
        {x.is_active && (
          <>
            <div className="grid grid-cols-2 gap-3">
              <Select label="Billing" value={x.billing_cycle} onChange={set('billing_cycle')}><option value="once">One time</option><option value="monthly">Monthly</option><option value="yearly">Yearly</option></Select>
              <Input label="Last day" type="date" hint="Empty = no end date" value={x.ends_at} onChange={set('ends_at')} />
              {f.key === 'extra_cards' && <Input label="Number of extra cards" type="number" min={1} value={x.quantity} onChange={set('quantity')} />}
            </div>
            <div className="grid grid-cols-2 gap-3">
              <Input label="Payment received (₹)" type="number" min={0} step="0.01" placeholder="0" hint={price ? `Price: ₹${num(price)}` : 'No price set'} value={x.amount} onChange={set('amount')} />
              <Select label="Paid by" value={x.method} onChange={set('method')}>{['upi', 'cash', 'bank', 'cheque', 'other'].map((m) => <option key={m} value={m}>{m}</option>)}</Select>
            </div>
            <p className="text-xs text-muted">A payment is added to Payments. It does not renew by itself.</p>
          </>
        )}
        <Button type="submit" className="w-full" loading={!!busy}>Save</Button>
      </form>
    </Modal>
  )
}

/* ───────────────────────── NFC cards ───────────────────────── */
function Cards() {
  const [f, setF] = useState({ search: '', status: '', from: '', to: '', page: 1 })
  const { data: d, error, reload } = useApi(`${U}/cards`, { params: f })
  const [open, setOpen] = useState(null)
  const [make, setMake] = useState(false)
  const [busy, run] = useAction()
  const set = (k) => (e) => setF({ ...f, [k]: e.target.value, page: 1 })
  const { page: _, ...filter } = f
  const csv = async () => {
    const b = await run('csv', () => api.get(`${U}/cards/export`, { params: filter, responseType: 'blob' }), null)
    if (b) saveFile(b, 'nfc-cards.csv')
  }
  return (
    <>
      <div className="mb-4 flex flex-wrap gap-2"><Button onClick={() => setMake(true)}><Plus className="h-4 w-4" />Generate cards</Button><Button variant="secondary" loading={busy === 'csv'} onClick={csv}>Export CSV</Button></div>
      <HowToWrite />
      <div className="mb-4 grid grid-cols-2 gap-3 lg:grid-cols-4">
        <Input icon={Search} aria-label="Search" placeholder="Card, label or company" value={f.search} onChange={set('search')} />
        <Select aria-label="Status" value={f.status} onChange={set('status')}><option value="">Every status</option>{STATUSES.map((s) => <option key={s} value={s}>{s}</option>)}</Select>
        <Input aria-label="From card" placeholder="From AB000001" value={f.from} onChange={set('from')} /><Input aria-label="To card" placeholder="To AB000100" value={f.to} onChange={set('to')} />
      </div>
      <ErrorNote>{error}</ErrorNote>
      {!d ? !error && <ListSkeleton /> : (
        <>
          <p className="mb-2 text-sm text-muted">{num(d.total)} cards</p>
          <Table rows={d.data} empty="No cards here" columns={[
            { header: 'Card', render: (c) => <span><b>{c.code}</b>{c.label && <span className="block text-xs text-muted">{c.label}</span>}</span> },
            { header: 'Business', render: (c) => c.company?.name || <span className="text-muted">Not assigned</span> },
            { header: 'Status', render: (c) => <Badge tone={cardTone[c.status]}>{c.status}</Badge> },
            { header: '', render: (c) => <CopyButton text={c.url} label="Copy URL" /> },
            { header: '', render: (c) => <Button variant="secondary" size="sm" onClick={() => setOpen(c.id)}>Manage</Button> },
          ]} />
          <Pager d={d} onPage={(page) => setF({ ...f, page })} />
        </>
      )}
      {make && <Generate onClose={() => setMake(false)} onDone={reload} />}
      {open && <CardModal id={open} onClose={() => { setOpen(null); reload() }} />}
    </>
  )
}

function Generate({ onClose, onDone }) {
  const [n, setN] = useState(100)
  const [busy, run] = useAction()
  const go = async (e) => {
    e.preventDefault()
    const r = await run('g', () => api.post(`${U}/cards/generate`, { count: Number(n) }), null)
    if (r) { setMade(r); onDone() }
  }
  const [made, setMade] = useState(null)
  return (
    <Modal open onClose={onClose} title="Generate cards">
      {made ? (
        <div className="text-center"><p className="text-lg font-bold">{num(made.count)} cards ready</p><p className="mt-1 text-muted">{made.from} to {made.to}. Use this range in the filter, then Export CSV to get the programming URLs.</p><Button className="mt-5" onClick={onClose}>Close</Button></div>
      ) : (
        <form onSubmit={go}>
          <div className="flex gap-2">{[100, 500, 1000].map((x) => <Button key={x} type="button" variant={Number(n) === x ? 'primary' : 'secondary'} className="flex-1" onClick={() => setN(x)}>{String(x)}</Button>)}</div>
          <Input label="How many" type="number" min={1} max={1000} required value={n} onChange={(e) => setN(e.target.value)} hint="Each card gets its own secret URL. Cards start unassigned." />
          <Button type="submit" className="w-full" loading={!!busy}>Generate</Button>
        </form>
      )}
    </Modal>
  )
}

function CardModal({ id, onClose }) {
  const { data: d, error, reload } = useApi(`${U}/cards/${id}`)
  const [find, setFind] = useState('')
  const { data: found } = useApi(`${U}/businesses`, { params: { search: find }, skip: find.trim().length < 2 })
  const [label, setLabel] = useState(null)
  const [next, setNext] = useState('')
  const [busy, run] = useAction()
  const confirm = useConfirm()
  if (!d) return <Modal open onClose={onClose} title="Card"><ErrorNote>{error}</ErrorNote>{!error && <ListSkeleton />}</Modal>
  const c = d.card
  const put = async (body) => { if (await run('put', () => api.put(`${U}/cards/${id}`, body))) { setFind(''); setLabel(null); setNext(''); reload() } }
  const assign = async (co) => {
    if (c.company && !(await confirm({ title: `Move ${c.code} to ${co.name}?`, message: `The card stops opening ${c.company.name}. The URL on the card stays the same.`, confirmText: 'Move', tone: 'warning' }))) return
    put({ company_id: co.id })
  }
  const takeBack = async () => { if (await confirm({ title: `Take ${c.code} back?`, message: 'The card stops working until it is assigned again.', confirmText: 'Take back', tone: 'warning' })) put({ company_id: null }) }
  return (
    <Modal open wide onClose={onClose} title={c.code}>
      <div className="space-y-6">
        <div className="flex flex-wrap items-center gap-2"><span className="min-w-0 flex-1 break-all rounded-xl bg-slate-50 px-3 py-2 text-sm">{c.url}</span><CopyButton text={c.url} label="Copy URL" /></div>
        <div>
          <div className="space-y-4">
            <div className="flex flex-wrap items-center gap-2"><Badge tone={cardTone[c.status]}>{c.status}</Badge><b>{c.company?.name || 'Not assigned'}</b>{c.company && <Button type="button" variant="ghost" size="sm" onClick={takeBack}>Take back</Button>}</div>
            {d.replaced_by && <p className="text-sm text-muted">Replaced by {d.replaced_by}</p>}
            {c.status !== 'replaced' && (
              <div>
                <Input label={c.company ? 'Move to another company' : 'Assign to a company'} icon={Search} placeholder="Company name or code" value={find} onChange={(e) => setFind(e.target.value)} />
                {find.trim().length >= 2 && found && <div className="mt-2 overflow-hidden rounded-2xl ring-1 ring-line">{found.data.slice(0, 6).map((x) => <button key={x.id} type="button" disabled={!!busy || x.id === c.company_id} onClick={() => assign(x)} className="flex min-h-11 w-full items-center justify-between gap-3 border-b border-line px-4 py-2 text-left text-sm last:border-0 hover:bg-slate-50 disabled:opacity-50"><b>{x.name}</b><span className="text-xs text-muted">{x.city}</span></button>)}{!found.data.length && <p className="px-4 py-3 text-sm text-muted">No company found</p>}</div>}
              </div>
            )}
            <form className="flex items-end gap-2" onSubmit={(e) => { e.preventDefault(); put({ label: label || null }) }}><div className="flex-1"><Input label="Label" placeholder="e.g. Cash counter" maxLength={80} value={label ?? c.label ?? ''} onChange={(e) => setLabel(e.target.value)} /></div><Button type="submit" variant="secondary" className="!mt-0" disabled={label === null}>Save</Button></form>
          </div>
        </div>
        {c.company && c.status !== 'replaced' && (
          <div className="space-y-3">
            <h4 className="font-bold">Status</h4>
            <div className="flex flex-wrap gap-2">{['active', 'inactive', 'lost', 'damaged'].map((s) => <Button key={s} type="button" size="sm" className="capitalize" variant={c.status === s ? 'primary' : 'secondary'} disabled={!!busy || c.status === s} onClick={() => put({ status: s })}>{s}</Button>)}</div>
            <form className="flex items-end gap-2" onSubmit={(e) => { e.preventDefault(); put({ status: 'replaced', replacement_code: next }) }}><div className="flex-1"><Input label="Replace with another card" placeholder="AB000123 (unassigned)" required value={next} onChange={(e) => setNext(e.target.value)} hint="The new card gets the same company and label." /></div><Button type="submit" variant="secondary" className="!mt-0 mb-6" disabled={!!busy}>Replace</Button></form>
          </div>
        )}
        <VisitChart data={d.analytics} group="day" only={['nfc', 'qr', 'clicks']} />
      </div>
    </Modal>
  )
}

function HowToWrite() {
  return (
    <details className="mb-4 rounded-[1.25rem] border border-line bg-white p-5 text-sm">
      <summary className="cursor-pointer text-base font-bold">How to write a card with the NFC Tools app</summary>
      <ol className="mt-3 list-decimal space-y-1.5 pl-5 text-slate-600">
        <li>Use NTAG213, NTAG215 or NTAG216 cards. All three have room for the URL.</li>
        <li>Copy the card&apos;s URL here with Copy URL.</li>
        <li>In NFC Tools open Write, Add a record, URL / URI, and paste it. Choose https:// only once.</li>
        <li>Press Write and hold the card to the back of the phone (top edge on an iPhone).</li>
        <li>Tap the card with another phone. The right company must open.</li>
        <li>Print the card number (for example AB000001) on the card, so you can find it here later.</li>
      </ol>
      <p className="mt-3 rounded-xl bg-accent-soft px-3 py-2">Do not use Lock tag: it is permanent. To stop strangers from overwriting a card, set a password in NFC Tools under Other instead, and keep it somewhere safe.</p>
    </details>
  )
}

/* ───────────────────────── AI ───────────────────────── */
function Ai() {
  const { data: d, error, setData } = useApi(`${U}/settings`)
  if (error) return <ErrorNote>{error}</ErrorNote>
  if (!d) return <Spinner />
  return <AiForm key={JSON.stringify(d.settings)} d={d} setData={setData} />
}

const LIMITS = [['global_daily', 'Whole platform, per day'], ['global_monthly', 'Whole platform, per month'], ['business_daily', 'Each business, per day'], ['business_monthly', 'Each business, per month']]

function AiForm({ d, setData }) {
  const [f, setF] = useState({ ...d.settings, warn_at: d.settings.warn_at.join(', ') })
  const [busy, run] = useAction()
  const set = (k) => (e) => setF({ ...f, [k]: e?.target ? e.target.value : e })
  const send = async (body) => { const r = await run('s', () => api.put(`${U}/settings`, body)); if (r) setData(r) }
  const save = (e) => {
    e.preventDefault()
    send({
      ai_provider: f.ai_provider, ai_failover: f.ai_failover, ...Object.fromEntries(LIMITS.map(([k]) => [k, orNull(f[k])])),
      max_input_chars: Number(f.max_input_chars), max_output_tokens: Number(f.max_output_tokens), timeout_s: Number(f.timeout_s), warn_at: String(f.warn_at).split(/[\s,]+/).filter(Boolean).map(Number),
    })
  }
  return (
    <div className="space-y-5">
      {!d.ai_master_switch && <ErrorNote>AI_REVIEW_ENABLED is false on the server. AI stays off whatever you choose here.</ErrorNote>}
      <Switch label="AI review assistant" hint="Emergency switch for the whole platform. NFC cards and QR codes keep working." checked={d.settings.ai_enabled} disabled={!!busy} onChange={(v) => send({ ai_enabled: v })} />
      <div className="grid items-start gap-5 lg:grid-cols-2">
        <div className="space-y-5">{d.providers.map((p) => <Provider key={p.key + p.is_enabled + p.model + p.key_source} p={p} main={d.settings.ai_provider === p.key} setData={setData} />)}</div>
        <div className="space-y-5">
          <Card>
            <h3 className="mb-3 font-semibold">Limits and failover</h3>
            <form onSubmit={save} className="space-y-4">
              <Select label="Main provider" value={f.ai_provider} onChange={set('ai_provider')}>{d.providers.map((p) => <option key={p.key} value={p.key}>{p.name}</option>)}</Select>
              <Switch label="Try another provider if it fails" hint="Only providers that you switched on are tried. Paid ones cost money." checked={f.ai_failover} onChange={set('ai_failover')} />
              <div className="grid grid-cols-2 gap-3">{LIMITS.map(([k, l]) => <Input key={k} label={l} type="number" min={0} placeholder="No limit" value={f[k] ?? ''} onChange={set(k)} />)}</div>
              <div className="grid grid-cols-2 gap-3">
                <Input label="Max feedback length" type="number" min={50} max={2000} value={f.max_input_chars} onChange={set('max_input_chars')} />
                <Input label="Max output tokens" type="number" min={100} max={4000} value={f.max_output_tokens} onChange={set('max_output_tokens')} />
                <Input label="Timeout (seconds)" type="number" min={3} max={25} value={f.timeout_s} onChange={set('timeout_s')} />
                <Input label="Warn at (%)" value={f.warn_at} onChange={set('warn_at')} />
              </div>
              <Button type="submit" className="w-full" loading={!!busy}>Save</Button>
            </form>
          </Card>
          <Card className="space-y-4"><h3 className="font-semibold">AI use counted by ABill</h3><QuotaBar label="Today" q={d.quota.daily} /><QuotaBar label="This month" q={d.quota.monthly} /><p className="text-xs text-muted">These are ABill&apos;s own counters. The provider has separate limits: <a className="font-bold text-brand" href="https://aistudio.google.com/rate-limit" target="_blank" rel="noopener">see Gemini limits in AI Studio</a>.</p></Card>
          <Card><h3 className="mb-2 font-semibold">Errors in the last 7 days</h3>{d.errors.length ? d.errors.map((e) => <div key={e.id} className="flex justify-between gap-3 border-b border-line py-2 text-sm last:border-0"><span>{AI_ERROR[e.error_code] || e.error_code}<span className="block text-xs text-muted">{e.provider} · {e.model}</span></span><span className="shrink-0 text-xs text-muted">{dt(e.created_at)}</span></div>) : <p className="text-sm text-muted">No errors.</p>}</Card>
        </div>
      </div>
    </div>
  )
}

function Provider({ p, main, setData }) {
  const toast = useToast()
  const confirm = useConfirm()
  const [f, setF] = useState({ model: p.model || '', api_key: '', is_paid: p.is_paid, priority: p.priority, input_price: p.input_price, output_price: p.output_price })
  const [busy, run] = useAction()
  const set = (k) => (e) => setF({ ...f, [k]: e?.target ? e.target.value : e })
  const put = async (body, key = 'save') => { const r = await run(key, () => api.put(`${U}/providers/${p.key}`, body)); if (r) { setF((x) => ({ ...x, api_key: '' })); setData(r) } }
  const enable = async (v) => {
    if (v && f.is_paid && !(await confirm({ title: `Allow paid use of ${p.name}?`, message: 'Every AI draft can cost money. The platform limits stop it when they are reached.', confirmText: 'Allow', tone: 'warning' }))) return
    put({ is_enabled: v, is_paid: f.is_paid }, 'on')
  }
  const test = async () => {
    const r = await run('test', () => api.post(`${U}/providers/${p.key}/test`), null)
    if (r?.ok) toast.success(`${p.name} answered with ${r.model}`)
    else if (r) toast.error(AI_ERROR[r.reason] || r.reason)
  }
  return (
    <Card>
      <div className="mb-3 flex flex-wrap items-center gap-2"><h3 className="mr-auto font-semibold">{p.name}</h3>{main && <Badge tone="blue">Main</Badge>}<Badge tone={!p.is_enabled ? 'slate' : p.configured ? 'green' : 'amber'}>{!p.is_enabled ? 'Off' : p.configured ? 'Ready' : 'Setup needed'}</Badge></div>
      <form className="space-y-4" onSubmit={(e) => { e.preventDefault(); put({ is_paid: f.is_paid, priority: Number(f.priority), model: f.model || null, input_price: Number(f.input_price) || 0, output_price: Number(f.output_price) || 0, ...(f.api_key ? { api_key: f.api_key } : {}) }) }}>
        <Switch label="Approved for use" checked={p.is_enabled} disabled={!!busy} onChange={enable} />
        <Input label="API key" type="password" autoComplete="new-password" placeholder={p.key_source ? 'Saved. Type a new key to replace it' : 'Paste the key'} hint={{ panel: 'Stored encrypted. It is never shown again.', env: 'Comes from the server .env file.' }[p.key_source] || 'No key yet.'} value={f.api_key} onChange={set('api_key')} />
        <Input label="Model" placeholder="Exact model name from the provider" value={f.model} onChange={set('model')} hint={p.model_source === 'env' ? 'Comes from the server .env file.' : undefined} />
        <Switch label="This key is billed" hint="On when the provider charges for this key. Needs platform limits." checked={f.is_paid} onChange={set('is_paid')} />
        <div className="grid grid-cols-3 gap-3"><Input label="Input $ / 1M" type="number" step="any" min={0} value={f.input_price} onChange={set('input_price')} /><Input label="Output $ / 1M" type="number" step="any" min={0} value={f.output_price} onChange={set('output_price')} /><Input label="Order" type="number" min={1} max={100} value={f.priority} onChange={set('priority')} /></div>
        <div className="flex flex-wrap gap-2"><Button type="submit" loading={busy === 'save'}>Save</Button><Button type="button" variant="secondary" loading={busy === 'test'} disabled={!p.configured} onClick={test}>Test connection</Button>{p.key_source === 'panel' && <Button type="button" variant="ghost" onClick={async () => { if (await confirm({ title: `Delete the ${p.name} key?`, message: 'Drafts from this provider stop until a new key is saved.', confirmText: 'Delete' })) put({ clear_key: true }) }}>Delete key</Button>}</div>
        {p.last_error && <p className="text-xs text-rose-700">Last error: {AI_ERROR[p.last_error] || p.last_error}, {ago(p.last_error_at)}</p>}
        {p.last_ok_at && <p className="text-xs text-muted">Last good answer: {ago(p.last_ok_at)}</p>}
        {p.key === 'gemini' && <p className="text-xs text-muted">On Gemini&apos;s free tier Google may use the text to improve its products. ABill sends only the rating, the chosen topics and the feedback, never a name or phone number.</p>}
      </form>
    </Card>
  )
}

/* ───────────────────────── Settings & prices ───────────────────────── */
function SettingsTab() {
  const { data: d, error, setData } = useApi(`${U}/settings`)
  if (error) return <ErrorNote>{error}</ErrorNote>
  if (!d) return <Spinner />
  return (
    <div className="grid items-start gap-5 lg:grid-cols-2">
      <div className="space-y-5">
        <Card>
          <h3 className="mb-1 font-semibold">One QR code for every business</h3>
          <p className="mb-4 text-sm text-muted">The customer allows location or searches by name, then confirms the business.</p>
          <QrDownload url={d.universal_url} name="abill-review-qr" />
          <p className="my-3 break-all rounded-xl bg-slate-50 px-3 py-2 text-center text-sm">{d.universal_url}</p>
          <div className="flex justify-center"><CopyButton text={d.universal_url} /></div>
          {/localhost|127\.0\.0\.1/.test(d.universal_url) && <p className="mt-3 text-sm font-semibold text-rose-700">This is a test address. Set REVIEW_PUBLIC_URL on the server before printing or writing cards.</p>}
        </Card>
        <Finder key={JSON.stringify(d.settings)} s={d.settings} setData={setData} />
      </div>
      <Card><h3 className="mb-1 font-semibold">Features and prices</h3><p className="mb-3 text-sm text-muted">Included = every company has it. Otherwise switch it on per company under Businesses.</p>{d.features.map((x) => <Price key={x.key} f={x} setData={setData} />)}</Card>
      <div className="lg:col-span-2"><BusinessTypes key={JSON.stringify(d.settings.business_types)} types={d.settings.business_types} onSave={(t) => api.put(`${U}/settings`, { business_types: t }).then((r) => setData(r.data))} /></div>
    </div>
  )
}

function Finder({ s, setData }) {
  const [f, setF] = useState(s)
  const [busy, run] = useAction()
  const save = async (e) => { e.preventDefault(); const r = await run('s', () => api.put(`${U}/settings`, { search_radius_m: Number(f.search_radius_m), max_accuracy_m: Number(f.max_accuracy_m), expired_policy: f.expired_policy })); if (r) setData(r) }
  return (
    <Card>
      <h3 className="mb-3 font-semibold">Finding a business</h3>
      <form onSubmit={save} className="space-y-4">
        <div className="grid grid-cols-2 gap-3"><Input label="Search radius (m)" type="number" min={20} max={20000} value={f.search_radius_m} onChange={(e) => setF({ ...f, search_radius_m: e.target.value })} /><Input label="Worst GPS accuracy (m)" type="number" min={10} max={20000} value={f.max_accuracy_m} onChange={(e) => setF({ ...f, max_accuracy_m: e.target.value })} /></div>
        <Select label="When a subscription has ended" value={f.expired_policy} onChange={(e) => setF({ ...f, expired_policy: e.target.value })}><option value="basic">Keep the page and Google link, stop AI</option><option value="block">Close the page</option></Select>
        <Button type="submit" className="w-full" loading={!!busy}>Save</Button>
      </form>
    </Card>
  )
}

function Price({ f, setData }) {
  const [x, setX] = useState(f)
  const [busy, run] = useAction()
  const set = (k) => (e) => setX({ ...x, [k]: e?.target ? e.target.value : e })
  const save = async (e) => {
    e.preventDefault()
    const r = await run('p', () => api.put(`${U}/features/${f.key}`, { is_included: x.is_included, price_once: orNull(x.price_once), price_monthly: orNull(x.price_monthly), price_yearly: orNull(x.price_yearly), ...(f.key === 'nfc_card' ? { included_quantity: orNull(x.included_quantity) } : {}) }))
    if (r) setData(r)
  }
  return (
    <form onSubmit={save} className="space-y-3 border-b border-line py-4 last:border-0">
      {f.key === 'extra_cards' ? <b className="text-sm">{FEATURE_NAMES[f.key]}</b> : <Switch label={FEATURE_NAMES[f.key]} hint="Included for everyone" checked={x.is_included} onChange={set('is_included')} />}
      <div className="grid grid-cols-3 gap-2">{[['price_once', 'One time ₹'], ['price_monthly', 'Monthly ₹'], ['price_yearly', 'Yearly ₹']].map(([k, l]) => <Input key={k} label={l} type="number" min={0} step="0.01" placeholder="–" value={x[k] ?? ''} onChange={set(k)} />)}</div>
      {f.key === 'nfc_card' && <Input label="Cards per company" type="number" min={0} placeholder="No limit" value={x.included_quantity ?? ''} onChange={set('included_quantity')} />}
      <Button type="submit" variant="secondary" size="sm" loading={!!busy}>Save</Button>
    </form>
  )
}
