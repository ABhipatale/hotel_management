import { useState } from 'react'
import { useApi } from '../lib/useApi'
import { dishNames } from '../lib/dishName'
import { num } from '../lib/format'
import { useI18n } from '../i18n'
import { Card, Chips, SectionTitle } from './ui'

const DAYS = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday']
const TOP = 5

/** Home screen: which dish sells how much on a Monday, a Tuesday ... a Sunday (opens on today's weekday). */
export default function WeekdaySales() {
  const { t, lang } = useI18n()
  const { data } = useApi('/dashboard/weekday-items')
  const [picked, setPicked] = useState(null)
  const [least, setLeast] = useState(false)
  const [all, setAll] = useState(false)
  if (!data?.days) return null
  const day = picked || data.today
  const d = data.days[day - 1]
  const sorted = least ? [...d.items].reverse() : d.items
  const rows = all ? sorted : sorted.slice(0, TOP)
  const max = d.items[0]?.qty || 1
  return (
    <Card>
      <SectionTitle
        title={t('Dish sales by day')}
        action={
          <div className="inline-flex shrink-0 overflow-hidden rounded-lg border border-line text-xs font-semibold">
            {[[false, 'Most sold'], [true, 'Least sold']].map(([k, label]) => (
              <button key={label} type="button" aria-pressed={least === k} onClick={() => setLeast(k)} className={`min-h-9 px-2.5 ${least === k ? 'bg-brand text-white' : 'text-muted'}`}>{t(label)}</button>
            ))}
          </div>
        }
      />
      <Chips items={DAYS.map((n, i) => [i + 1, n])} value={day} onChange={(k) => { setPicked(k); setAll(false) }} />
      <p className="mb-1 text-xs text-muted">{t('Last {n} weeks together', { n: data.weeks })} · {t('{n} dishes in total', { n: num(d.total) })}</p>
      {rows.length ? rows.map((i) => (
        <div key={i.name} className="border-b border-line py-2.5 last:border-0">
          <div className="flex items-center justify-between gap-3 text-sm"><span className="min-w-0 truncate font-bold">{dishNames(i, lang).main}</span><b className="tabular shrink-0">{num(i.qty)}</b></div>
          <div className="mt-1.5 h-1.5 overflow-hidden rounded-full bg-canvas"><div className="h-full rounded-full bg-brand" style={{ width: `${Math.max(2, (i.qty / max) * 100)}%` }} /></div>
        </div>
      )) : <p className="py-8 text-center text-sm text-muted">{t('No dishes sold on this day')}</p>}
      {sorted.length > TOP && <button type="button" onClick={() => setAll(!all)} className="mt-1 min-h-11 w-full text-sm font-bold text-brand">{all ? t('Show less') : t('Show all ({n})', { n: sorted.length })}</button>}
    </Card>
  )
}
