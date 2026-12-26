import { useNavigate } from 'react-router-dom'
import { useAuth } from '../context/AuthContext'
import { useToast } from '../context/ToastContext'
import { useT } from '../i18n'

/**
 * A printer error toast. Logins that can open Settings (the owner) also get a small "Printer settings" button in it that opens
 * Settings -> Printer on the right tab, so a wrong or missing printer can be fixed in one tap. Others see the message only.
 * job: 'bill' (bills) or 'kot' (kitchen slips).
 */
export function usePrintError(job = 'bill') {
  const toast = useToast()
  const t = useT()
  const nav = useNavigate()
  const { can, company } = useAuth()
  return (e) => {
    const msg = e?.message ? t(e.message) : t('Printing failed')
    const tab = job === 'kot' && company?.kot_print ? 'kot' : 'bill'
    const action = can('settings.manage') ? { label: t('Printer settings'), onClick: () => nav(`/app/settings?printer=${tab}`) } : null
    toast.error(msg, action ? { action } : undefined)
  }
}
