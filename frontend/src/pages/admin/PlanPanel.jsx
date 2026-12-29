import { useState } from 'react'
import { api } from '../../lib/api'
import { useApi } from '../../lib/useApi'
import { dateKey, dateOnly, money, today } from '../../lib/format'
import { useT } from '../../i18n'
import { useToast } from '../../context/ToastContext'
import { Button, Input, ListSkeleton, Select } from '../../components/ui'
import PlanBadge from '../../components/PlanBadge'

const METHODS = [['cash', 'Cash'], ['upi', 'UPI'], ['bank', 'Bank transfer'], ['cheque', 'Cheque'], ['razorpay', 'Razorpay'], ['other', 'Other']]
export const MethodOptions = () => {
  const t = useT()
  return METHODS.map(([v, l]) => <option key={v} value={v}>{t(l)}</option>)
}
const methodName = (p) => METHODS.find(([v]) => v === (p.mode === 'offline' ? p.method : p.gateway))?.[1] || p.gateway || '—'

/** Manage company: when the plan ends (editable), and the payments received for it. */
export default function PlanPanel({ companyId, onChange }) {
  const t = useT()
  const { data, loading, reload } = useApi(`/admin/companies/${companyId}`)
  if (loading) return <ListSkeleton rows={1} />
  if (!data) return null
  const sub = data.company.current_subscription
  const done = () => { reload(); onChange() }
  return (
    <div className="space-y-4 rounded-2xl bg-canvas p-4 ring-1 ring-line">
      <div className="flex items-center justify-between gap-3">
        <div className="text-sm font-semibold">{t('Plan & expiry')}</div>
        <PlanBadge sub={sub} />
      </div>
      {sub && <ExpiryDate key={sub.ends_at} companyId={companyId} sub={sub} onDone={done} />}
      <Payments companyId={companyId} rows={data.payments.filter((p) => ['paid', 'refunded'].includes(p.status))} onDone={done} />
    </div>
  )
}

function ExpiryDate({ companyId, sub, onDone }) {
  const t = useT()
  const toast = useToast()
  const saved = dateKey(sub.ends_at)
  const [date, setDate] = useState(saved)
  const [busy, setBusy] = useState(false)
  const save = async (e) => {
    e.preventDefault(); setBusy(true)
    try { await api.patch(`/admin/companies/${companyId}/subscription`, { ends_on: date }); toast.success(t('Expiry date saved')); onDone() } catch (x) { toast.error(x) } finally { setBusy(false) }
  }
  return (
    <form onSubmit={save} className="space-y-3">
      <Input label="Expiry date" type="date" required min={today()} value={date} onChange={(e) => setDate(e.target.value)} hint="The plan works until the end of this day. No payment is recorded." />
      <Button type="submit" className="w-full" loading={busy} disabled={!date || date === saved}>{t('Save date')}</Button>
    </form>
  )
}

function Payments({ companyId, rows, onDone }) {
  const t = useT()
  const toast = useToast()
  const [f, setF] = useState(null)
  const [busy, setBusy] = useState(false)
  const s = (k) => (e) => setF({ ...f, [k]: e.target.value })
  const save = async (e) => {
    e.preventDefault(); setBusy(true)
    try { await api.post(`/admin/companies/${companyId}/payments`, f); toast.success(t('Payment added')); setF(null); onDone() } catch (x) { toast.error(x) } finally { setBusy(false) }
  }
  return (
    <div className="space-y-3 border-t border-line pt-4">
      <div className="flex items-center justify-between gap-3">
        <div className="text-sm font-semibold">{t('Payments')}</div>
        {!f && <Button size="sm" variant="secondary" onClick={() => setF({ amount: '', method: 'cash', note: '', paid_on: today() })}>{t('Add payment')}</Button>}
      </div>
      {f && (
        <form onSubmit={save} className="space-y-3 rounded-xl bg-white p-3 ring-1 ring-line">
          <Input label="Amount (₹)" type="number" min="1" step="0.01" inputMode="decimal" required value={f.amount} onChange={s('amount')} />
          <Select label="Method" value={f.method} onChange={s('method')}><MethodOptions /></Select>
          <Input label="Payment date" type="date" required max={today()} value={f.paid_on} onChange={s('paid_on')} />
          <Input label={f.method === 'razorpay' ? 'Razorpay payment ID / reference' : 'Reference / note'} value={f.note} onChange={s('note')} />
          <p className="text-xs text-muted">{t('Adds the money only; the expiry date does not change. Razorpay payments made in the app are added by themselves.')}</p>
          <div className="flex gap-2">
            <Button type="submit" className="flex-1" loading={busy}>{t('Add payment')}</Button>
            <Button type="button" variant="secondary" disabled={busy} onClick={() => setF(null)}>{t('Cancel')}</Button>
          </div>
        </form>
      )}
      {rows.length ? rows.map((p) => (
        <div key={p.id} className="flex items-center justify-between gap-3 rounded-xl bg-white px-3 py-2 text-sm ring-1 ring-line">
          <div className="min-w-0"><div className="font-bold">{money(p.amount)}</div><div className="truncate text-xs text-muted">{[t(methodName(p)), p.note].filter(Boolean).join(' · ')}</div></div>
          <div className="shrink-0 text-xs text-muted">{dateOnly(p.paid_at)}</div>
        </div>
      )) : <p className="text-xs text-muted">{t('No payments yet')}</p>}
    </div>
  )
}
