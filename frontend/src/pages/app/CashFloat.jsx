import { useState } from 'react'
import { Minus, Plus, Trash2 } from 'lucide-react'
import { api } from '../../lib/api'
import { useApi } from '../../lib/useApi'
import { dateOnly, money, today } from '../../lib/format'
import { useToast } from '../../context/ToastContext'
import { useConfirm } from '../../context/ConfirmContext'
import { useAuth } from '../../context/AuthContext'
import { useT } from '../../i18n'
import { Button, Card, Empty, ErrorNote, Input, ListSkeleton, Modal, PageHeader } from '../../components/ui'

const QUICK = [500, 1000, 2000, 5000]

/** Change money: the owner's own cash put in the drawer. A book of its own, never counted in sales, expenses or profit. */
export default function CashFloat() {
  const toast = useToast()
  const ask = useConfirm()
  const t = useT()
  const { user } = useAuth()
  const [range, setRange] = useState({ from: today().slice(0, 8) + '01', to: today() })
  const { data, loading, reload, error } = useApi('/cash-float', { params: range })
  const [edit, setEdit] = useState(null)
  const [busy, setBusy] = useState(false)

  const start = (type) => setEdit({ type, amount: '', entry_date: today(), note: '' })
  const save = async (e) => {
    e.preventDefault()
    if (busy) return
    setBusy(true)
    try {
      await api.post('/cash-float', edit)
      toast.success(t(edit.type === 'in' ? 'Change money added' : 'Money taken out'))
      setEdit(null); reload()
    } catch (x) { toast.error(x) } finally { setBusy(false) }
  }
  const del = async (x) => {
    if (!(await ask({ title: t('Delete this entry?'), message: t('The change money in the drawer will be corrected.'), confirmText: t('Delete') }))) return
    try { await api.delete(`/cash-float/${x.id}`); reload() } catch (e) { toast.error(e) }
  }

  return (
    <>
      <PageHeader title={t('Change money')} sub={t('Your own cash kept in the drawer to give change')} />
      {error ? <ErrorNote>{error}</ErrorNote> : loading && !data ? <ListSkeleton /> : (
        <>
          <Card>
            <div className="text-sm font-semibold text-muted">{t('Your money in the drawer now')}</div>
            <div className="tabular mt-1 text-3xl font-extrabold tracking-tight">{money(data?.balance)}</div>
            <p className="mt-1 text-xs text-muted">{t('Not counted in sales, expenses or profit.')}</p>
            <div className="mt-4 grid grid-cols-2 gap-3">
              <Button onClick={() => start('in')}><Plus className="h-4 w-4" /> {t('Add money')}</Button>
              <Button variant="secondary" disabled={!(data?.balance > 0)} onClick={() => start('out')}><Minus className="h-4 w-4" /> {t('Take out')}</Button>
            </div>
          </Card>

          <div className="my-4 grid grid-cols-2 gap-3 sm:max-w-md">
            <Input type="date" aria-label={t('From')} value={range.from} max={range.to} onChange={(e) => e.target.value && setRange({ ...range, from: e.target.value })} />
            <Input type="date" aria-label={t('To')} value={range.to} min={range.from} max={today()} onChange={(e) => e.target.value && setRange({ ...range, to: e.target.value })} />
          </div>
          <p className="mb-2 text-sm text-muted">{t('Added')}: <b className="text-ink">{money(data?.added)}</b> · {t('Taken out')}: <b className="text-ink">{money(data?.taken)}</b></p>

          {data?.entries?.length ? (
            <div className="space-y-2.5">
              {data.entries.map((x) => (
                <div key={x.id} className="flex items-center gap-3 rounded-[1.25rem] border border-line/70 bg-white p-3.5 shadow-card">
                  <span className={`grid h-10 w-10 shrink-0 place-items-center rounded-xl ${x.type === 'in' ? 'bg-emerald-50 text-emerald-700' : 'bg-amber-50 text-amber-700'}`}>{x.type === 'in' ? <Plus className="h-5 w-5" /> : <Minus className="h-5 w-5" />}</span>
                  <div className="min-w-0 flex-1">
                    <div className="text-sm font-bold">{t(x.type === 'in' ? 'Added' : 'Taken out')}</div>
                    <div className="break-words text-xs text-muted">{[dateOnly(x.entry_date), x.by, x.note].filter(Boolean).join(' · ')}</div>
                  </div>
                  <b className="tabular shrink-0">{x.type === 'in' ? '+' : '−'} {money(x.amount)}</b>
                  {user?.role === 'owner' && <button type="button" onClick={() => del(x)} aria-label={t('Delete')} className="grid h-11 w-11 shrink-0 place-items-center rounded-xl bg-rose-50 active:bg-rose-100"><Trash2 className="h-5 w-5 text-rose-600" /></button>}
                </div>
              ))}
            </div>
          ) : <Empty title={t('No entries in these dates')} />}
        </>
      )}

      <Modal open={!!edit} onClose={() => setEdit(null)} title={t(edit?.type === 'out' ? 'Take out' : 'Add money')}>
        {edit && (
          <form onSubmit={save} className="space-y-3">
            <Input label={t('Amount (₹)')} type="number" inputMode="decimal" min="0.01" step="0.01" max={edit.type === 'out' ? data?.balance : undefined} required autoFocus value={edit.amount} onChange={(e) => setEdit({ ...edit, amount: e.target.value })} />
            {edit.type === 'in' && (
              <div className="grid grid-cols-4 gap-2">
                {QUICK.map((q) => <button key={q} type="button" aria-pressed={Number(edit.amount) === q} onClick={() => setEdit({ ...edit, amount: String(q) })} className={`min-h-11 rounded-xl border text-sm font-bold ${Number(edit.amount) === q ? 'border-brand bg-brand text-white' : 'border-line bg-white'}`}>₹{q}</button>)}
              </div>
            )}
            <Input label={t('Date')} type="date" required max={today()} value={edit.entry_date} onChange={(e) => setEdit({ ...edit, entry_date: e.target.value })} />
            <Input label={t('Note (optional)')} maxLength={255} value={edit.note} onChange={(e) => setEdit({ ...edit, note: e.target.value })} />
            <Button type="submit" className="w-full" loading={busy}>{t('Save')}</Button>
          </form>
        )}
      </Modal>
    </>
  )
}
