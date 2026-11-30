import { useState } from 'react'
import { ChevronRight, Printer, X } from 'lucide-react'
import { tableText } from '../lib/format'
import { useT } from '../i18n'
import { Modal } from './ui'

/**
 * "KOT not printed" (company switch kot_unprinted_alert): one slim bar at the bottom of the sticky app header, so it is always in
 * sight and never covers a control, however many slips wait. Tapping the text always opens the order on the Orders page (`onOpen`);
 * the white button is always about printing. One slip: what it is, Print KOT and ×. Several: how many and the newest; Print KOT
 * opens the list (newest first) with Print KOT for each. × hides a slip on this device only (the order card keeps its red mark).
 * A slip arriving under the finger can't be printed by mistake: the bar itself prints nothing while several wait, and the open list
 * keeps its order (later slips are added at the bottom).
 * On wide screens the bar is exactly h-12 (--kotbar in Layout): the New order cart leaves that much room.
 */
export default function KotUnprintedBar({ kots, onOpen, onPrint, onClose, printing }) {
  const t = useT()
  const [open, setOpen] = useState(false)
  const [order, setOrder] = useState([]) // slip ids as the list was opened
  const n = kots.length
  if (open && !n) setOpen(false) // everything printed or hidden: the list must not open by itself for the next slip
  if (!n) return null

  const newest = [...kots].sort((a, b) => b.id - a.id)
  const k = newest[0]
  const at = (x) => { const i = order.indexOf(x.id); return i < 0 ? order.length + x.id : i }
  const list = [...kots].sort((a, b) => at(a) - at(b))
  const role = (s) => t(s.role === 'captain' ? 'Captain' : s.role === 'waiter' ? 'Waiter' : s.role === 'counter' ? 'Counter manager' : 'Owner')
  const place = (x) => (x.order?.table?.number ? `${tableText(t, x.order.table.number)}${x.order.table.section ? ` · ${x.order.table.section}` : ''}` : x.order?.type === 'takeaway' ? t('Takeaway') : x.order?.type === 'delivery' ? t('Delivery') : t('New order'))
  const status = (x) => t(x.type === 'cancel' ? 'Cancel KOT #{n} not printed' : 'KOT #{n} not printed', { n: x.number })
  const sender = (x) => (x.sender ? `${role(x.sender)}: ${x.sender.name}` : '')
  const dishes = (x, max) => (x.items || []).slice(0, max).map((i) => `${i.quantity} x ${i.name}${i.variant ? ` (${i.variant})` : ''}`).join(', ') + ((x.items || []).length > max ? '…' : '')
  const printLabel = (x) => (printing === x.id ? t('Printing…') : t('Print KOT'))
  // the tappable text (plain text for a login without the Orders page)
  const Tap = onOpen ? 'button' : 'div'
  const tap = (x) => (onOpen ? { type: 'button', onClick: () => { setOpen(false); onOpen(x) }, title: t('Open Orders') } : {})

  return (
    <div role="status" aria-live="polite" className="bg-rose-600 text-white">
      {n === 1 ? (
        <div className="flex items-center gap-2.5 py-1 pr-1.5 lg:h-12 lg:py-0 lg:pr-6">
          <Tap {...tap(k)} className="flex min-h-11 min-w-0 flex-1 items-center gap-2.5 pl-4 text-left lg:pl-8">
            <Printer className="hidden h-5 w-5 shrink-0 sm:block" />
            <span className="min-w-0 flex-1 leading-tight lg:flex lg:items-baseline lg:gap-2.5">
              {/* the status wraps on phones, never cut: in Marathi the "not" comes last ("प्रिंट झाले नाही"), so a cut line would read "printed" */}
              <span className="block text-[13px] font-extrabold lg:shrink-0">{status(k)}</span>
              <span className="block truncate text-xs font-medium text-white/85">{[place(k), sender(k), dishes(k, 3)].filter(Boolean).join(' · ')}</span>
            </span>
          </Tap>
          <button type="button" onClick={() => onPrint(k)} disabled={!!printing} className="inline-flex min-h-11 shrink-0 items-center lg:min-h-0">
            <span className="inline-flex min-h-9 items-center rounded-full bg-white px-3.5 text-xs font-extrabold text-rose-700 transition active:scale-95">{printLabel(k)}</span>
          </button>
          <button type="button" aria-label={t('Close')} onClick={() => onClose(k.id)} className="grid h-11 w-10 shrink-0 place-items-center rounded-xl text-white/80 active:bg-white/15"><X className="h-4 w-4" /></button>
        </div>
      ) : (
        <div className="flex min-h-12 items-center gap-2.5 py-1 pr-3 lg:h-12 lg:py-0 lg:pr-6">
          <Tap {...tap(k)} className="flex min-h-11 min-w-0 flex-1 items-center gap-2.5 pl-4 text-left lg:pl-8">
            <Printer className="hidden h-5 w-5 shrink-0 sm:block" />
            <span className="min-w-0 flex-1 leading-tight lg:flex lg:items-baseline lg:gap-2.5">
              <span className="block text-[13px] font-extrabold lg:shrink-0">{t('{n} KOTs not printed', { n })}</span>
              <span className="block truncate text-xs font-medium text-white/85">{t('Newest: {what}', { what: `${place(k)} · KOT #${k.number}` })}</span>
            </span>
          </Tap>
          <button type="button" aria-haspopup="dialog" onClick={() => { setOrder(newest.map((x) => x.id)); setOpen(true) }} className="inline-flex min-h-11 shrink-0 items-center lg:min-h-0">
            <span className="inline-flex min-h-9 items-center gap-1 rounded-full bg-white pl-3.5 pr-2 text-xs font-extrabold text-rose-700 transition active:scale-95">{t('Print KOT')}<ChevronRight className="h-4 w-4" /></span>
          </button>
        </div>
      )}

      <Modal open={open && n > 0} onClose={() => setOpen(false)} title="KOTs not printed">
        <div className="space-y-2.5">
          {list.map((x) => (
            <div key={x.id} className="rounded-2xl bg-rose-50 p-3.5 ring-1 ring-rose-200">
              <div className="flex items-start gap-2">
                <Tap {...tap(x)} className="min-w-0 flex-1 text-left leading-tight">
                  <span className="block text-base font-extrabold text-ink">{place(x)}{onOpen && <ChevronRight className="ml-0.5 inline h-4 w-4 align-[-2px] text-slate-400" />}</span>
                  <span className="mt-0.5 block text-xs font-bold text-rose-700">{status(x)}</span>
                </Tap>
                <button type="button" aria-label={t('Hide')} onClick={() => onClose(x.id)} className="-mr-1.5 -mt-1.5 grid h-11 w-11 shrink-0 place-items-center rounded-xl text-slate-400 active:bg-rose-100"><X className="h-4 w-4" /></button>
              </div>
              <div className="mt-1 text-xs leading-snug text-slate-600">{[sender(x), dishes(x, 6)].filter(Boolean).join(' · ')}</div>
              <button type="button" onClick={() => onPrint(x)} disabled={!!printing} className="mt-2.5 inline-flex min-h-11 w-full items-center justify-center gap-2 rounded-full bg-rose-600 px-4 text-sm font-extrabold text-white transition active:scale-[0.98] disabled:opacity-60"><Printer className="h-4 w-4" />{printLabel(x)}</button>
            </div>
          ))}
        </div>
      </Modal>
    </div>
  )
}
