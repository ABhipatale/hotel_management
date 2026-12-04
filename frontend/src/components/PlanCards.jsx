import { Check, Clock, ShieldCheck } from 'lucide-react'
import { money } from '../lib/format'
import { useT } from '../i18n'
import { Button, Card } from './ui'

export const INCLUDED = ['Unlimited staff & tables', 'QR menu ordering', 'Thermal bill printing', 'Reports & inventory', 'Expenses & profit tracking']

export function ConfirmingBanner({ confirming, checking, onCheck }) {
  const t = useT()
  if (!confirming) return null
  return (
    <Card className="border-amber-200 !bg-amber-50">
      <div className="flex flex-wrap items-center justify-between gap-3">
        <div className="flex items-start gap-3">
          <span className="grid h-10 w-10 shrink-0 place-items-center rounded-xl bg-amber-100 text-amber-700"><Clock className="h-5 w-5" /></span>
          <div>
            <div className="text-sm font-extrabold text-amber-950">{t('Confirming your payment — please do not pay again.')}</div>
            <div className="mt-0.5 text-xs text-amber-800">{t('If money was deducted, your plan will start automatically once verified.')}</div>
          </div>
        </div>
        {confirming.manual && (
          <Button size="sm" variant="secondary" loading={checking} onClick={onCheck}>{t('Check payment status')}</Button>
        )}
      </div>
    </Card>
  )
}

/** Monthly / yearly price cards with the shared "included" list. `onBuy(cycle)`; `busy` is the cycle being paid. */
export default function PlanCards({ price, onBuy, busy, verb = 'Buy' }) {
  const t = useT()
  const saving = price.price_monthly * 12 - price.price_yearly
  return (
    <>
      <div className="grid gap-4 sm:grid-cols-2">
        <Card className="flex flex-col">
          <div className="text-sm font-bold text-muted">{t('Monthly')}</div>
          <div className="tabular mt-1 text-[34px] font-extrabold leading-tight tracking-tight">{money(price.price_monthly)}</div>
          <div className="text-sm text-muted">{t('per month')}</div>
          <Button className="mt-5 w-full" size="lg" loading={busy === 'monthly'} disabled={!!busy} onClick={() => onBuy('monthly')}>{t(`${verb} 1 month`)}</Button>
        </Card>

        <Card className="relative flex flex-col !border-brand ring-2 ring-brand/20">
          {saving > 0 && <span className="absolute right-4 top-4 rounded-full bg-accent px-3 py-1 text-xs font-extrabold text-white">{t('Save {amount}', { amount: money(saving) })}</span>}
          <div className="text-sm font-bold text-brand">{t('Yearly · best value')}</div>
          <div className="tabular mt-1 text-[34px] font-extrabold leading-tight tracking-tight">{money(price.price_yearly)}</div>
          <div className="text-sm text-muted">{t('per year · {amount}/month', { amount: money(price.price_yearly / 12) })}</div>
          <Button variant="accent" className="mt-5 w-full" size="lg" loading={busy === 'yearly'} disabled={!!busy} onClick={() => onBuy('yearly')}>{t(`${verb} 1 year`)}</Button>
        </Card>
      </div>

      <Card className="mt-4">
        <div className="mb-3 text-sm font-extrabold">{t('Included in both')}</div>
        <ul className="grid gap-2 text-sm font-medium sm:grid-cols-2">
          {INCLUDED.map((x) => <li key={x} className="flex items-center gap-2"><Check className="h-4 w-4 shrink-0 text-brand" strokeWidth={3} />{t(x)}</li>)}
        </ul>
      </Card>
      <p className="mt-3 flex items-center gap-1.5 text-xs text-muted"><ShieldCheck className="h-4 w-4 shrink-0" /> {t('Secure online payment. Your plan starts the moment payment succeeds.')}</p>
    </>
  )
}
