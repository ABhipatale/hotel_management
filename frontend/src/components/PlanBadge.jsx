import { planState } from '../lib/planState'
import { useT } from '../i18n'
import { Badge } from './ui'

/** Plan expired / N days left / Awaiting purchase, in one coloured label. */
export default function PlanBadge({ sub }) {
  const t = useT()
  const { key, days } = planState(sub)
  if (key === 'none') return <Badge tone="amber">{t('Awaiting purchase')}</Badge>
  if (key === 'expired') return <Badge tone="red">{t('Plan expired')}</Badge>
  return <Badge tone={key === 'expiring' ? 'amber' : 'green'}>{days === 1 ? t('1 day left') : t('{n} days left', { n: days })}</Badge>
}
