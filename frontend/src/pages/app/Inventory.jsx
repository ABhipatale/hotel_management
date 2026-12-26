import { useState } from 'react'
import { AlertTriangle, Plus } from 'lucide-react'
import { api } from '../../lib/api'
import { useApi } from '../../lib/useApi'
import { dt } from '../../lib/format'
import { useToast } from '../../context/ToastContext'
import { useT } from '../../i18n'
import { useAuth } from '../../context/AuthContext'
import Recipes from '../../components/Recipes'
import { Badge, Button, Chips, Input, Modal, PageHeader, Select, Spinner, Table } from '../../components/ui'

export default function Inventory() {
  const toast = useToast()
  const t = useT()
  const { company } = useAuth()
  const [tab, setTab] = useState('stock')
  const { data, loading, reload, error } = useApi('/inventory')
  const [edit, setEdit] = useState(null)
  const [move, setMove] = useState(null)
  const [hist, setHist] = useState(null)

  const save = async (e) => {
    e.preventDefault()
    try { edit.id ? await api.put(`/inventory/${edit.id}`, edit) : await api.post('/inventory', edit); toast.success(t('Saved')); setEdit(null); reload() } catch (x) { toast.error(x) }
  }
  const doMove = async (e) => {
    e.preventDefault()
    try { await api.post(`/inventory/${move.id}/move`, move); toast.success(t('Stock updated')); setMove(null); reload() } catch (x) { toast.error(x) }
  }
  const history = async (i) => { try { setHist({ item: i, rows: (await api.get(`/inventory/${i.id}/transactions`)).data }) } catch (e) { toast.error(e) } }

  if (error) return <p className="rounded-xl bg-amber-50 p-3 text-sm text-amber-800">{error}</p>
  if (loading) return <Spinner />
  const tabs = company?.recipe_stock_enabled ? <Chips items={[['stock', 'Stock'], ['recipes', 'Recipes']]} value={tab} onChange={setTab} /> : null
  if (tabs && tab === 'recipes') return <><PageHeader title={t('Recipes')} sub={t('What one plate of each dish uses. Every paid bill takes it off the stock.')} />{tabs}<Recipes stock={data || []} /></>
  return (
    <>
      <PageHeader title={t('Inventory')} sub={t('Raw materials and stock levels')} actions={<Button onClick={() => setEdit({ name: '', unit: 'kg', quantity: 0, min_quantity: 0 })}><Plus className="h-4 w-4" /> {t('Add item')}</Button>} />
      {tabs}
      <Table rows={data} columns={[
        { header: t('Item'), render: (i) => <span className="flex items-center gap-2 font-medium">{i.low_stock && <AlertTriangle className="h-4 w-4 text-amber-500" />}{i.name}</span> },
        { header: t('In stock'), render: (i) => <Badge tone={i.low_stock ? 'red' : 'green'}>{Number(i.quantity)} {i.unit}</Badge> },
        { header: t('Alert at'), render: (i) => `${Number(i.min_quantity)} ${i.unit}` },
        { header: '', className: 'text-right', render: (i) => (
          <div className="flex justify-end gap-1.5">
            <Button size="sm" onClick={() => setMove({ id: i.id, name: i.name, type: 'in', quantity: '', note: '' })}>{t('Stock')}</Button>
            <Button size="sm" variant="ghost" onClick={() => history(i)}>{t('History')}</Button>
            <Button size="sm" variant="ghost" onClick={() => setEdit(i)}>{t('Edit')}</Button>
          </div>
        ) },
      ]} />

      <Modal open={!!edit} onClose={() => setEdit(null)} title={edit?.id ? t('Edit item') : t('Add item')}>
        {edit && (
          <form onSubmit={save} className="space-y-3">
            <Input label={t('Name')} required value={edit.name} onChange={(e) => setEdit({ ...edit, name: e.target.value })} />
            <Input label={t('Unit')} required value={edit.unit} onChange={(e) => setEdit({ ...edit, unit: e.target.value })} />
            {!edit.id && <Input label={t('Opening quantity')} type="number" min="0" step="0.001" value={edit.quantity} onChange={(e) => setEdit({ ...edit, quantity: e.target.value })} />}
            <Input label={t('Low-stock alert level')} type="number" min="0" step="0.001" value={edit.min_quantity} onChange={(e) => setEdit({ ...edit, min_quantity: e.target.value })} />
            <Button type="submit" className="w-full">{t('Save')}</Button>
          </form>
        )}
      </Modal>

      <Modal open={!!move} onClose={() => setMove(null)} title={t('Stock · {name}', { name: move?.name })}>
        {move && (
          <form onSubmit={doMove} className="space-y-3">
            <Select label={t('Action')} value={move.type} onChange={(e) => setMove({ ...move, type: e.target.value })}><option value="in">{t('Stock in (purchase)')}</option><option value="out">{t('Stock out (used / wasted)')}</option><option value="adjust">{t('Set exact quantity')}</option></Select>
            <Input label={t('Quantity')} type="number" min="0" step="0.001" required value={move.quantity} onChange={(e) => setMove({ ...move, quantity: e.target.value })} />
            <Input label={t('Note')} value={move.note} onChange={(e) => setMove({ ...move, note: e.target.value })} />
            <Button type="submit" className="w-full">{t('Update stock')}</Button>
          </form>
        )}
      </Modal>

      <Modal open={!!hist} onClose={() => setHist(null)} title={t('History · {name}', { name: hist?.item.name })}>
        {hist && (hist.rows.length ? hist.rows.map((r) => <div key={r.id} className="flex justify-between border-b border-line py-2 text-sm last:border-0"><span><Badge tone={r.type === 'in' ? 'green' : r.type === 'out' ? 'red' : 'blue'}>{t(r.type === 'in' ? 'Stock in' : r.type === 'out' ? 'Stock out' : 'Adjusted')}</Badge> {Number(r.quantity)} {r.note && <span className="text-muted">· {r.bill_id ? r.note.replace('Sold: bill', t('Sold: bill')) : r.note}</span>}</span><span className="text-xs text-muted">{dt(r.created_at)}</span></div>) : <p className="py-8 text-center text-sm text-muted">{t('No movements yet')}</p>)}
      </Modal>
    </>
  )
}
