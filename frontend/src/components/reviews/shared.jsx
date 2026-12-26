import { useRef, useState } from 'react'
import { QRCodeCanvas, QRCodeSVG } from 'qrcode.react'
import { Check, Copy, Download } from 'lucide-react'
import { Area, AreaChart, CartesianGrid, ResponsiveContainer, Tooltip, XAxis, YAxis } from 'recharts'
import { useToast } from '../../context/ToastContext'
import { useT } from '../../i18n'
import { num } from '../../lib/format'
import { Button, Card, Chips, cx } from '../ui'

export function CopyButton({ text, label = 'Copy link', ...p }) {
  const toast = useToast()
  const [done, setDone] = useState(false)
  const copy = async () => {
    try { await navigator.clipboard.writeText(text); setDone(true); setTimeout(() => setDone(false), 1800) } catch { toast.error('Copying is blocked by the browser. Select the link and copy it.') }
  }
  return <Button type="button" variant="secondary" size="sm" {...p} onClick={copy}>{done ? <Check className="h-4 w-4" /> : <Copy className="h-4 w-4" />}{done ? 'Copied' : label}</Button>
}

export function saveFile(blob, name) {
  const url = URL.createObjectURL(blob)
  const a = document.createElement('a')
  a.href = url
  a.download = name
  a.click()
  setTimeout(() => URL.revokeObjectURL(url), 5000)
}

/** A QR code with downloads for print: PNG (1600 px) and SVG (any size). Level Q keeps it readable on a scratched card. */
export function QrDownload({ url, name, size = 168 }) {
  const box = useRef(null)
  const png = () => box.current.querySelector('canvas').toBlob((b) => saveFile(b, `${name}.png`), 'image/png')
  const svg = () => {
    const el = box.current.querySelector('svg.qr').cloneNode(true)
    el.setAttribute('xmlns', 'http://www.w3.org/2000/svg')
    saveFile(new Blob([el.outerHTML], { type: 'image/svg+xml' }), `${name}.svg`)
  }
  return (
    <div ref={box} className="flex flex-col items-center gap-3">
      <QRCodeSVG className="qr rounded-xl ring-1 ring-line" value={url} size={size} level="Q" marginSize={4} />
      <QRCodeCanvas value={url} size={1600} level="Q" marginSize={4} className="!hidden" />
      <div className="flex flex-wrap justify-center gap-2">
        <Button type="button" variant="secondary" size="sm" onClick={png}><Download className="h-4 w-4" />PNG</Button>
        <Button type="button" variant="secondary" size="sm" onClick={svg}><Download className="h-4 w-4" />SVG</Button>
      </div>
    </div>
  )
}

const LINES = [['nfc', 'NFC taps', '#17645F'], ['qr', 'QR visits', '#FF6845'], ['drafts', 'AI drafts', '#7C7468'], ['clicks', 'Google link taps', '#2E2925']]

/** One measure at a time, so the lines never hide each other. */
export function VisitChart({ data, group, onGroup, only }) {
  const t = useT()
  const lines = LINES.filter(([k]) => !only || only.includes(k))
  const [what, setWhat] = useState(lines[0][0])
  const [, name, color] = lines.find(([k]) => k === what)
  const label = (d) => (group === 'month' ? d : `${d.slice(8)}/${d.slice(5, 7)}`)
  return (
    <Card>
      <div className="flex flex-wrap items-center justify-between gap-x-4">
        <h3 className="mb-3 font-semibold">{t('Activity')}</h3>
        {onGroup && <Chips value={group} onChange={onGroup} items={[['day', 'Daily'], ['week', 'Weekly'], ['month', 'Monthly']]} />}
      </div>
      <div className="mb-4 grid grid-cols-2 gap-2 sm:grid-cols-4">
        {lines.map(([k, n, c]) => (
          <button key={k} type="button" aria-pressed={what === k} onClick={() => setWhat(k)} className={cx('min-h-14 rounded-2xl px-3 py-2 text-left ring-1 transition', what === k ? 'bg-canvas ring-slate-400' : 'ring-line hover:bg-slate-50')}>
            <span className="flex items-center gap-1.5 text-xs font-semibold text-muted"><i className="h-2 w-2 rounded-full" style={{ background: c }} />{t(n)}</span>
            <span className="tabular text-lg font-extrabold">{num(data.total[k])}</span>
          </button>
        ))}
      </div>
      <div className="h-56">
        <ResponsiveContainer>
          <AreaChart data={data.series} margin={{ left: -22, right: 6, top: 6 }}>
            <CartesianGrid strokeDasharray="3 3" vertical={false} stroke="#E4DCD0" />
            <XAxis dataKey="date" tickFormatter={label} fontSize={11} minTickGap={22} /><YAxis allowDecimals={false} fontSize={11} />
            <Tooltip formatter={(v) => [num(v), t(name)]} />
            <Area type="monotone" dataKey={what} stroke={color} strokeWidth={2} fill={color} fillOpacity={0.12} isAnimationActive={false} />
          </AreaChart>
        </ResponsiveContainer>
      </div>
    </Card>
  )
}

/** Used / limit with the warning steps (80 / 90 / 100 %). Our own counters, not the provider's. */
export function QuotaBar({ label, q }) {
  const t = useT()
  const p = q.percent
  return (
    <div>
      <div className="flex items-baseline justify-between gap-3 text-sm"><span className="font-semibold">{t(label)}</span><span className="tabular text-muted">{q.limit === null ? t('{n} used, no limit set', { n: num(q.used) }) : t('{n} of {m}', { n: num(q.used), m: num(q.limit) })}</span></div>
      {q.limit !== null && <div className="mt-1.5 h-2 overflow-hidden rounded-full bg-slate-200"><div className={cx('h-full rounded-full', p >= 100 ? 'bg-rose-600' : q.warning ? 'bg-accent' : 'bg-brand')} style={{ width: `${Math.min(100, p)}%` }} /></div>}
      {q.warning && <p className="mt-1 text-xs font-semibold text-rose-700">{p >= 100 ? t('Limit reached. Customers write their review themselves until it resets.') : t('{n}% of the limit is used.', { n: p })}</p>}
    </div>
  )
}

export const FEATURE_NAMES = { google_review: 'Google review page', nfc_card: 'NFC review cards', ai_assistant: 'AI review assistant', advanced_analytics: 'Advanced analytics', extra_cards: 'Extra NFC cards' }
export const AI_BLOCK = {
  disabled: 'AI is switched off by the platform.', subscription: 'Your ABill subscription has ended.', plan: 'The AI assistant is not part of your plan.', not_configured: 'No AI provider is set up yet.', quota: 'The AI limit is used up for now.',
}
export const AI_ERROR = {
  rate_limited: 'Provider limit reached (429)', invalid_key: 'The API key is wrong or was deleted', billing: 'Billing problem at the provider', forbidden: 'The key may not use this model', model_unavailable: 'This model does not exist or was retired',
  timeout: 'No answer in time', network: 'The provider could not be reached', provider_error: 'Error at the provider', bad_request: 'The provider refused the request', blocked: 'Blocked by the provider\'s safety filter', cut_off: 'The answer was cut off: raise "Max output tokens"',
  empty: 'Empty answer', wrong_language: 'Answered in the wrong language', quota: 'ABill limit for the platform reached', not_configured: 'Key or model missing',
}
export const cardTone = { unassigned: 'slate', active: 'green', inactive: 'amber', lost: 'red', damaged: 'red', replaced: 'violet' }

/** Coordinates of this device: for someone standing in the shop. */
export const herePosition = () => new Promise((ok, no) => {
  if (!navigator.geolocation) { no(new Error('This browser cannot give a location.')); return }
  navigator.geolocation.getCurrentPosition(({ coords }) => ok(coords), () => no(new Error('Location was not allowed. Type the coordinates from Google Maps instead.')), { enableHighAccuracy: true, timeout: 15000 })
})
