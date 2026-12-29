import { useEffect, useState } from 'react'
import { api } from '../../lib/api'
import { useApi } from '../../lib/useApi'
import { dt, money, today } from '../../lib/format'
import { useI18n, useT } from '../../i18n'
import { useToast } from '../../context/ToastContext'
import { Badge, Button, Card, ErrorNote, Input, ListSkeleton, Modal, PageHeader, Select, Spinner, Stat, statusTone, Table, Textarea } from '../../components/ui'

/** This month and the 23 before it, newest first: [['2026-12', 'December 2026'], ...] (Indian calendar). */
const lastMonths = (lang) => {
  const [y, m] = today().split('-').map(Number)
  return Array.from({ length: 24 }, (_, i) => {
    const d = new Date(Date.UTC(y, m - 1 - i, 1))
    return [d.toISOString().slice(0, 7), d.toLocaleDateString(`${lang}-IN`, { timeZone: 'UTC', month: 'long', year: 'numeric' })]
  })
}

export function AdminPayments() {
  const toast = useToast()
  const tr = useT()
  const { lang } = useI18n()
  const [month, setMonth] = useState(() => today().slice(0, 7))
  const [page, setPage] = useState(1)
  const { data, loading, error, reload } = useApi('/admin/payments', { params: { month: month || undefined, page } })
  const [checkingId, setCheckingId] = useState(null)

  const check = async (p) => {
    setCheckingId(p.id)
    try {
      const { data: res } = await api.post(`/admin/payments/${p.id}/check`)
      toast.success(res.activated ? 'Payment confirmed. Subscription updated' : (res.note || 'Payment checked'))
      reload()
    } catch (e) { toast.error(e) } finally { setCheckingId(null) }
  }

  return (
    <>
      <PageHeader title="Payment history" sub="All subscription payments across companies" />
      <div className="mb-4 max-w-xs">
        <Select label="Month" value={month} onChange={(e) => { setMonth(e.target.value); setPage(1) }}>
          <option value="">{tr('All months')}</option>
          {lastMonths(lang).map(([v, l]) => <option key={v} value={v}>{l}</option>)}
        </Select>
      </div>
      {error ? <ErrorNote>{error}</ErrorNote> : loading || !data ? <ListSkeleton /> : <>
      <div className="mb-4 grid grid-cols-2 gap-3 lg:grid-cols-3">
        <Stat label="Total received" value={money(data.summary.total)} tone="green" />
        <Stat label="Razorpay" value={money(data.summary.razorpay)} />
        <Stat label="Cash, UPI, bank & other" value={money(data.summary.other)} />
      </div>
      <Table rows={data.data} columns={[
        { header: 'Invoice', key: 'invoice_no' },
        { header: 'Company', render: (p) => p.company?.name },
        { header: 'Amount', render: (p) => (
          <div>
            <div>{money(p.amount)}</div>
            {Number(p.refunded_amount) > 0 && <div className="text-xs text-amber-700">{tr('Refunded')}: {money(p.refunded_amount)}</div>}
          </div>
        ) },
        { header: 'Type', render: (p) => <Badge tone={p.mode === 'offline' ? 'amber' : 'green'} dot={false}>{p.mode === 'offline' ? 'Offline' : 'Online'}</Badge> },
        { header: 'Method', render: (p) => (
          <div>
            <div>{p.mode === 'offline' ? [p.method, p.note].filter(Boolean).join(' · ') || '—' : p.gateway || '—'}</div>
            {p.gateway_payment_id && <div className="text-xs text-muted">{p.gateway_payment_id}</div>}
          </div>
        ) },
        { header: 'Status', render: (p) => (
          <div className="space-y-1">
            <div className="flex flex-wrap items-center gap-1.5">
              <Badge tone={statusTone(p.status)}>{p.status}</Badge>
              {p.status === 'paid' && Number(p.refunded_amount) > 0 && <Badge tone="amber">{tr('Partial refund')}</Badge>}
              {p.review_note && <Badge tone="red">{tr('Needs review')}</Badge>}
            </div>
            {p.review_note && <div className="text-xs text-rose-700">{p.review_note}</div>}
          </div>
        ) },
        { header: 'Paid', render: (p) => dt(p.paid_at) },
        { header: '', className: 'text-right', render: (p) => p.gateway === 'razorpay' && p.gateway_ref ? <Button size="sm" variant="secondary" loading={checkingId === p.id} onClick={() => check(p)}>Check</Button> : null },
      ]} />
      {data.last_page > 1 && (
        <div className="mt-4 flex items-center justify-center gap-3 text-sm">
          <Button size="sm" variant="secondary" disabled={page <= 1} onClick={() => setPage(page - 1)}>{tr('Previous')}</Button>
          <span className="tabular text-muted">{data.current_page} / {data.last_page}</span>
          <Button size="sm" variant="secondary" disabled={page >= data.last_page} onClick={() => setPage(page + 1)}>{tr('Next')}</Button>
        </div>
      )}
      </>}
    </>
  )
}

export function AdminTickets() {
  const toast = useToast()
  const tr = useT()
  const { data, loading, reload } = useApi('/admin/tickets')
  const [t, setT] = useState(null)
  const save = async () => {
    try { await api.put(`/admin/tickets/${t.id}`, { reply: t.reply, status: t.status }); toast.success('Updated'); setT(null); reload() } catch (e) { toast.error(e) }
  }
  if (loading) return <Spinner />
  return (
    <>
      <PageHeader title="Support requests" />
      <Table rows={data.data} columns={[
        { header: 'Company', render: (x) => x.company?.name },
        { header: 'Subject', key: 'subject' },
        { header: 'Status', render: (x) => <Badge tone={statusTone(x.status)}>{tr(x.status.replace('_', ' '))}</Badge> },
        { header: 'Created', render: (x) => dt(x.created_at) },
        { header: '', render: (x) => <Button size="sm" variant="secondary" onClick={() => setT(x)}>Open</Button> },
      ]} />
      <Modal open={!!t} onClose={() => setT(null)} title={t?.subject}>
        {t && (
          <div className="space-y-3">
            <p className="whitespace-pre-wrap rounded-xl bg-slate-50 p-3 text-sm">{t.message}</p>
            <Textarea label="Reply" value={t.reply || ''} onChange={(e) => setT({ ...t, reply: e.target.value })} />
            <Select label="Status" value={t.status} onChange={(e) => setT({ ...t, status: e.target.value })}>
              {['open', 'in_progress', 'resolved', 'closed'].map((s) => <option key={s} value={s}>{tr(s.replace('_', ' '))}</option>)}
            </Select>
            <Button className="w-full" onClick={save}>Save</Button>
          </div>
        )}
      </Modal>
    </>
  )
}

const SETTING_KEYS = [
  ['support_email', 'Support email'], ['support_phone', 'Support phone'], ['payment_gateway', 'Payment gateway (e.g. razorpay)'],
  ['gateway_key_id', 'Gateway key ID'], ['expiry_policy_note', 'Expiry policy note'],
]

export function AdminSettings() {
  const toast = useToast()
  const tr = useT()
  const { data, loading } = useApi('/admin/settings')
  const [f, setF] = useState({})
  useEffect(() => { if (data) setF(data) }, [data])
  const save = async () => {
    try { await api.put('/admin/settings', { settings: f }); toast.success('Settings saved') } catch (e) { toast.error(e) }
  }
  if (loading) return <Spinner />
  return (
    <>
      <PageHeader title="Platform settings" />
      <Card className="max-w-xl space-y-3">
        {SETTING_KEYS.map(([k, l]) => <Input key={k} label={l} value={f[k] || ''} onChange={(e) => setF({ ...f, [k]: e.target.value })} />)}
        <p className="text-xs text-muted">{tr('Never store gateway secret keys here — keep them in server environment variables.')}</p>
        <Button onClick={save}>Save settings</Button>
      </Card>
    </>
  )
}
