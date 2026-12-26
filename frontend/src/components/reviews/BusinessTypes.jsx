import { useState } from 'react'
import { Plus, Trash2 } from 'lucide-react'
import { useToast } from '../../context/ToastContext'
import { Button, Card, Input, Select } from '../ui'

const slug = (s) => s.toLowerCase().replace(/[^a-z0-9]+/g, '_').replace(/^_|_$/g, '').slice(0, 36)
/** A key is made once from the English name; later renames keep it, because companies are linked to it. */
const freeKey = (name, used) => { const base = slug(name).padEnd(2, 'x'); let k = base; for (let i = 2; used.includes(k); i++) k = `${base}_${i}`; return k }

/** Kinds of business and what customers can say something about, in three languages. */
export default function BusinessTypes({ types, onSave }) {
  const toast = useToast()
  const [list, setList] = useState(types)
  const [at, setAt] = useState(0)
  const [busy, setBusy] = useState(false)
  const type = list[at]
  const change = (patch) => setList(list.map((x, i) => (i === at ? { ...x, ...patch } : x)))
  const aspect = (i, patch) => change({ aspects: type.aspects.map((x, j) => (j === i ? { ...x, ...patch } : x)) })
  const save = async (e) => {
    e.preventDefault()
    setBusy(true)
    try {
      const used = list.map((x) => x.key).filter(Boolean)
      await onSave(list.map((x) => {
        const key = x.key || freeKey(x.en, used)
        used.push(key)
        const mine = x.aspects.map((a) => a.key).filter(Boolean)
        return { ...x, key, aspects: x.aspects.map((a) => { const k = a.key || freeKey(a.en, mine); mine.push(k); return { ...a, key: k } }) }
      }))
      toast.success('Saved')
    } catch (x) { toast.error(x) } finally { setBusy(false) }
  }
  const add = () => { setList([...list, { key: '', en: '', mr: '', hi: '', aspects: [{ key: '', en: '', mr: '', hi: '' }] }]); setAt(list.length) }
  const names = (x, on) => ['en', 'mr', 'hi'].map((l) => <Input key={l} aria-label={{ en: 'English', mr: 'Marathi', hi: 'Hindi' }[l]} placeholder={{ en: 'English', mr: 'मराठी', hi: 'हिंदी' }[l]} required maxLength={60} value={x[l]} onChange={(e) => on({ [l]: e.target.value })} />)
  return (
    <Card>
      <h3 className="mb-1 font-semibold">Types of business</h3>
      <p className="mb-4 text-sm text-muted">Each type has its own topics. Customers mark a topic good, okay or bad.</p>
      <form onSubmit={save} className="space-y-4">
        <div className="flex items-end gap-2"><div className="flex-1"><Select label="Type" value={at} onChange={(e) => setAt(Number(e.target.value))}>{list.map((x, i) => <option key={i} value={i}>{x.en || 'New type'}</option>)}</Select></div><Button type="button" variant="secondary" onClick={add}><Plus className="h-4 w-4" />Add</Button>{list.length > 1 && <Button type="button" variant="ghost" aria-label="Delete this type" onClick={() => { setList(list.filter((_, i) => i !== at)); setAt(0) }}><Trash2 className="h-4 w-4" /></Button>}</div>
        <div className="grid gap-2 sm:grid-cols-3">{names(type, change)}</div>
        <div className="space-y-3 border-l-2 border-line pl-4">
          <b className="text-sm">Topics</b>
          {type.aspects.map((x, i) => <div key={i} className="flex items-start gap-2"><div className="grid flex-1 gap-2 sm:grid-cols-3">{names(x, (p) => aspect(i, p))}</div><Button type="button" variant="ghost" aria-label="Delete this topic" disabled={type.aspects.length < 2} onClick={() => change({ aspects: type.aspects.filter((_, j) => j !== i) })}><Trash2 className="h-4 w-4" /></Button></div>)}
          {type.aspects.length < 12 && <Button type="button" variant="soft" size="sm" onClick={() => change({ aspects: [...type.aspects, { key: '', en: '', mr: '', hi: '' }] })}><Plus className="h-4 w-4" />Add topic</Button>}
        </div>
        <Button type="submit" loading={busy}>Save types</Button>
      </form>
    </Card>
  )
}
