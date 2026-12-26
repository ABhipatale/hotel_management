import { useState } from 'react'
import { Plus, Search, Trash2 } from 'lucide-react'
import { api } from '../lib/api'
import { useApi } from '../lib/useApi'
import { dishNames } from '../lib/dishName'
import { useToast } from '../context/ToastContext'
import { useI18n } from '../i18n'
import { Badge, Button, Chips, Input, Modal, Select, Spinner } from './ui'

/** The units a recipe may use for a stock item (same families as StockService::factor on the server), the handy small one first. */
const unitsFor = (unit) => {
  const u = String(unit || '').trim().toLowerCase()
  if (/^(kgs?|kilos?|kilogram|g|gms?|grams?)$/.test(u)) return ['g', 'kg']
  if (/^(l|ltr|lit(er|re)|ml|millilit(er|re))$/.test(u)) return ['ml', 'l']
  return [unit]
}
const blank = { inventory_item_id: '', quantity: '', unit: '' }

/** Every dish with its recipe: what one plate takes off the stock. A size (Half / Full) can have its own amounts. */
export default function Recipes({ stock }) {
  const { t, lang } = useI18n()
  const toast = useToast()
  const { data, loading, error, reload } = useApi('/recipes')
  const [q, setQ] = useState('')
  const [dish, setDish] = useState(null)
  const [lines, setLines] = useState([]) // of every size; `variant` '' = the main recipe
  const [size, setSize] = useState('')
  const [busy, setBusy] = useState(false)

  const open = async (d) => {
    try {
      const r = (await api.get(`/recipes/${d.id}`)).data.lines
      setLines(r.length ? r.map((l) => ({ variant: l.variant || '', inventory_item_id: l.inventory_item_id, name: l.name, stock_unit: l.stock_unit, quantity: l.quantity, unit: l.unit })) : [{ ...blank, variant: '' }])
      setSize('')
      setDish(d)
    } catch (e) { toast.error(e) }
  }
  const set = (i, patch) => setLines((ls) => ls.map((l, k) => (k === i ? { ...l, ...patch } : l)))
  const pick = (i, id) => {
    const s = stock.find((x) => x.id === Number(id))
    set(i, { inventory_item_id: s?.id || '', stock_unit: s?.unit, name: s?.name, unit: s ? unitsFor(s.unit)[0] : '' })
  }
  const save = async (e) => {
    e.preventDefault()
    setBusy(true)
    try {
      await api.put(`/recipes/${dish.id}`, { lines: lines.filter((l) => l.inventory_item_id).map((l) => ({ variant: l.variant || null, inventory_item_id: l.inventory_item_id, quantity: l.quantity, unit: l.unit })) })
      toast.success(t('Recipe saved'))
      setDish(null)
      reload()
    } catch (x) { toast.error(x) } finally { setBusy(false) }
  }

  if (error) return <p className="rounded-xl bg-amber-50 p-3 text-sm text-amber-800">{error}</p>
  if (loading) return <Spinner />
  if (!stock.length) return <p className="rounded-xl bg-amber-50 p-3 text-sm text-amber-800">{t('First add your ingredients (paneer, rice, oil...) in the Stock tab. Then set what each dish uses here.')}</p>
  const find = q.trim().toLowerCase()
  const rows = (data || []).filter((d) => !find || `${d.name} ${d.name_mr || ''} ${d.code || ''}`.toLowerCase().includes(find))
  return (
    <>
      <Input icon={Search} placeholder={t('Search dish')} aria-label={t('Search dish')} value={q} onChange={(e) => setQ(e.target.value)} />
      <div className="mt-3 grid gap-2 sm:grid-cols-2 lg:grid-cols-3">
        {rows.map((d) => {
          const n = dishNames(d, lang)
          return (
            <button key={d.id} onClick={() => open(d)} className="flex min-h-14 items-center justify-between gap-3 rounded-2xl border border-line/70 bg-white px-4 py-2.5 text-left shadow-card transition active:scale-[0.99]">
              <span className="min-w-0"><span className="block truncate font-bold">{n.main}</span>{n.sub && <span className="block truncate text-xs text-muted">{n.sub}</span>}</span>
              <Badge tone={d.ingredients ? 'green' : 'slate'}>{d.ingredients ? t('{n} ingredients', { n: d.ingredients }) : t('No recipe')}</Badge>
            </button>
          )
        })}
      </div>

      <Modal open={!!dish} onClose={() => setDish(null)} title={dish ? dishNames(dish, lang).main : ''} wide>
        {dish && (
          <form onSubmit={save}>
            {dish.variants.length > 0 && <Chips items={[['', dish.base_variant_name || t('Regular')], ...dish.variants.map((v) => [v, v])]} value={size} onChange={setSize} />}
            <p className="text-sm text-muted">{size && !lines.some((l) => l.variant === size) ? t('This size has no amounts of its own, so it uses the main recipe.') : t('Amounts used for 1 plate')}</p>
            {lines.map((l, i) => l.variant === size && (
              <div key={i} className="grid grid-cols-[1fr_5.5rem_auto] items-end gap-2 rounded-2xl bg-canvas p-3 ring-1 ring-line sm:grid-cols-[1fr_8rem_6rem_auto]">
                <div className="col-span-3 sm:col-span-1">
                  <Select label={t('Ingredient')} required value={l.inventory_item_id} onChange={(e) => pick(i, e.target.value)}>
                    <option value="">{t('Choose')}</option>
                    {l.inventory_item_id && !stock.some((s) => s.id === l.inventory_item_id) && <option value={l.inventory_item_id}>{l.name}</option>}
                    {stock.map((s) => <option key={s.id} value={s.id}>{s.name}</option>)}
                  </Select>
                </div>
                <Input label={t('Quantity')} type="number" inputMode="decimal" min="0.001" step="0.001" required value={l.quantity} onChange={(e) => set(i, { quantity: e.target.value })} />
                <Select label={t('Unit')} value={l.unit} onChange={(e) => set(i, { unit: e.target.value })}>
                  {[...new Set([...unitsFor(l.stock_unit), l.unit])].filter(Boolean).map((u) => <option key={u} value={u}>{u}</option>)}
                </Select>
                <Button type="button" variant="ghost" aria-label={t('Remove')} onClick={() => setLines(lines.filter((_, k) => k !== i))}><Trash2 className="h-4 w-4 text-rose-600" /></Button>
              </div>
            ))}
            <Button type="button" variant="secondary" className="w-full" onClick={() => setLines([...lines, { ...blank, variant: size }])}><Plus className="h-4 w-4" /> {t('Add ingredient')}</Button>
            <Button type="submit" size="lg" loading={busy} className="w-full">{t('Save')}</Button>
          </form>
        )}
      </Modal>
    </>
  )
}
