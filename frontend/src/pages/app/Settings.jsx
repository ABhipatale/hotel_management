import { kotPrefs } from '../../lib/kotSlip'
import { useEffect, useState } from 'react'
import { useSearchParams } from 'react-router-dom'
import { validUpi } from '../../lib/upiQr'
import { api, toFormData } from '../../lib/api'
import { useApi } from '../../lib/useApi'
import { useAuth } from '../../context/AuthContext'
import { useToast } from '../../context/ToastContext'
import { dt } from '../../lib/format'
import { useT } from '../../i18n'
import ImagePicker from '../../components/ImagePicker'
import SavedPrinter from '../../components/SavedPrinter'
import KotPrintSettings from '../../components/KotPrintSettings'
import BillLanguageSettings, { DevicePaperSetting } from '../../components/BillLanguageSettings'
import ApprovalSettings from '../../components/ApprovalSettings'
import { ChevronRight, Printer } from 'lucide-react'
import { Button, Card, Chips, Input, Modal, PageHeader, Select, Spinner, Textarea } from '../../components/ui'

export default function Settings() {
  const { refresh, hasFeature, company: shop, user } = useAuth()
  const t = useT()
  const toast = useToast()
  const { data: company, loading } = useApi('/company')
  const { data: printer } = useApi('/printer')
  const { data: logs } = useApi('/audit-logs')
  const { data: tickets, reload: reloadTickets } = useApi('/support')
  const [f, setF] = useState(null)
  const [logo, setLogo] = useState(null)
  const [icon, setIcon] = useState(null)
  const [removeIcon, setRemoveIcon] = useState(false)
  const [p, setP] = useState(null)
  // ?printer=bill|kot (the "Printer settings" button on a printer error) opens Settings -> Printer on that tab straight away
  const [query, setQuery] = useSearchParams()
  const [printerOpen, setPrinterOpen] = useState(() => ['bill', 'kot'].includes(query.get('printer'))) // Settings -> Printer: the bill printer, bill language and kitchen printer live in one place
  const [ptab, setPtab] = useState(() => (query.get('printer') === 'kot' && shop?.kot_print ? 'kot' : 'bill'))
  const closePrinter = () => { setPrinterOpen(false); if (query.get('printer')) setQuery({}, { replace: true }) }
  const [tk, setTk] = useState({ subject: '', message: '' })

  useEffect(() => { if (company) setF(company) }, [company])
  useEffect(() => { if (printer) setP(printer); else if (printer === null) setP({ paper_width: '80mm', connection: 'browser', use_escpos: true, show_logo: true }) }, [printer])

  const saveCompany = async (e) => {
    e.preventDefault()
    const { logo_url, logo_path, icon_url, icon_path, brand_color, id, uid, slug, status, created_at, updated_at, deleted_at, settings, business_name, ...rest } = f
    try {
      const body = toFormData({ ...rest, logo, icon, remove_icon: removeIcon || undefined })
      // toFormData skips empty values, so a field the owner CLEARED (e.g. the bill header) was never sent and the old text stayed: send those as empty
      ;['phone', 'email', 'address', 'city', 'state', 'pin_code', 'gst_number', 'upi_id', 'upi_name', 'bill_header', 'bill_footer'].forEach((k) => { if (k in rest && !rest[k] && !body.has(k)) body.append(k, '') })
      const { data } = await api.post('/company', body)
      setF(data); setLogo(null); setIcon(null); setRemoveIcon(false)
      toast.success(t('Branding updated'))
      await refresh()
    } catch (x) { toast.error(x) }
  }
  const savePrinter = async (e) => {
    e.preventDefault()
    // a device whose kitchen slips go to the bill printer also takes its paper width (a separate kitchen printer keeps its own)
    try { if (!localStorage.getItem('hms.kot.width') && p.paper_width && !kotPrefs.hasOwnPrinter()) kotPrefs.setWidth(p.paper_width) } catch { /* ignore */ }
    try { await api.put('/printer', { paper_width: p.paper_width, connection: p.connection, ip_address: p.ip_address || null, port: p.port || null, use_escpos: !!p.use_escpos, show_logo: !!p.show_logo }); toast.success(t('Printer settings saved')) } catch (x) { toast.error(x) }
  }
  const ticket = async (e) => {
    e.preventDefault()
    try { await api.post('/support', tk); setTk({ subject: '', message: '' }); toast.success(t('Support request sent')); reloadTickets() } catch (x) { toast.error(x) }
  }
  const s = (k) => (e) => setF({ ...f, [k]: e.target.value })

  if (loading || !f || !p) return <Spinner />
  return (
    <>
      <PageHeader title="Settings" sub="Branding, bill layout and printer" />
      <div className="grid gap-5 lg:grid-cols-2">
        <Card>
          <h3 className="mb-3 font-semibold">{t('Company & branding')}</h3>
          <form onSubmit={saveCompany} className="space-y-3">
            <Input label="Company name" required value={f.name || ''} onChange={s('name')} />
            <div className="grid grid-cols-2 gap-3"><Input label="Phone" value={f.phone || ''} onChange={s('phone')} /><Input label="GST number" value={f.gst_enabled === false ? '' : f.gst_number || ''} onChange={s('gst_number')} disabled={f.gst_enabled === false} placeholder={f.gst_enabled === false ? 'GST is off' : ''} hint={f.gst_enabled === false ? 'GST is switched off for your business. Ask the administrator to turn it on.' : undefined} /></div>
            <Input label="Address" value={f.address || ''} onChange={s('address')} />
            {shop?.upi_qr_enabled && <div className="grid grid-cols-2 gap-3">
              <Input label="UPI ID (payment QR on bill)" placeholder="hotel@upi" autoCapitalize="none" autoComplete="off" value={f.upi_id || ''} onChange={s('upi_id')} hint={f.upi_id && !validUpi(f.upi_id) ? 'Enter a valid UPI ID like name@bank' : 'Prints a scan-to-pay QR with the exact amount on unpaid bills. Leave empty for no QR.'} />
              <Input label="Name in UPI app" placeholder={f.name || ''} value={f.upi_name || ''} onChange={s('upi_name')} />
            </div>}
            <div className="grid grid-cols-3 gap-3"><Input label="City" value={f.city || ''} onChange={s('city')} /><Input label="State" value={f.state || ''} onChange={s('state')} /><Input label="PIN" value={f.pin_code || ''} onChange={s('pin_code')} /></div>
            <div className="space-y-5 rounded-2xl bg-slate-50 p-4">
              <ImagePicker label="Company logo" hint="Shown in the app header, on bills and on your QR menu. Any shape; PNG with transparent background looks best." current={f.logo_url} file={logo} onChange={setLogo} rounded="rounded-2xl" fit="object-contain bg-white" />
              <ImagePicker raw label="App icon" hint="The icon on the phone home screen when installed. Square PNG, at least 512 x 512 px (min 192)." current={removeIcon ? null : f.icon_url} file={icon} onChange={(x) => { setIcon(x); setRemoveIcon(false) }} onRemove={f.icon_url ? () => setRemoveIcon(true) : undefined} />
            </div>
            <Textarea label="Bill header" value={f.bill_header || ''} onChange={s('bill_header')} />
            <Textarea label="Bill footer" value={f.bill_footer || ''} onChange={s('bill_footer')} />
            <Button type="submit" className="w-full">Save branding</Button>
          </form>
        </Card>

        <div className="space-y-5">
          <Card>
            <button type="button" onClick={() => setPrinterOpen(true)} className="flex w-full items-center gap-3 text-left">
              <span className="grid h-11 w-11 shrink-0 place-items-center rounded-xl bg-brand-soft text-brand"><Printer className="h-5 w-5" /></span>
              <span className="min-w-0 flex-1">
                <span className="block font-semibold">{t('Printer')}</span>
                <span className="block text-xs text-muted">{t('Bill printer, bill language and kitchen slip printer')}</span>
              </span>
              <ChevronRight className="h-5 w-5 shrink-0 text-muted" />
            </button>
          </Card>

          {user?.role === 'owner' && (
            <Card>
              <h3 className="mb-3 font-semibold">{t('Approvals')}</h3>
              <ApprovalSettings />
            </Card>
          )}

          <Card>
            <h3 className="mb-3 font-semibold">{t('Contact support')}</h3>
            <form onSubmit={ticket} className="space-y-3">
              <Input label="Subject" required value={tk.subject} onChange={(e) => setTk({ ...tk, subject: e.target.value })} />
              <Textarea label="Message" required value={tk.message} onChange={(e) => setTk({ ...tk, message: e.target.value })} />
              <Button type="submit" variant="secondary" className="w-full">Send</Button>
            </form>
            {tickets?.slice(0, 3).map((x) => <div key={x.id} className="mt-3 rounded-xl bg-slate-50 p-3 text-sm"><b>{x.subject}</b> <span className="text-xs text-muted">· {t(x.status)}</span>{x.reply && <p className="mt-1 text-muted">{t('Reply: {text}', { text: x.reply })}</p>}</div>)}
          </Card>
        </div>

        <Card className="lg:col-span-2">
          <h3 className="mb-3 font-semibold">{t('Audit log')}</h3>
          <div className="max-h-72 overflow-y-auto">
            {logs?.length ? logs.map((l) => <div key={l.id} className="flex flex-col gap-0.5 border-b border-line py-2 text-sm last:border-0 sm:flex-row sm:justify-between sm:gap-3"><span>{l.action}{l.entity ? ` · ${l.entity} #${l.entity_id}` : ''}</span><span className="text-xs text-muted">{dt(l.created_at)} · {l.ip}</span></div>) : <p className="py-6 text-center text-sm text-muted">{t('Nothing logged yet')}</p>}
          </div>
        </Card>
      </div>

      <Modal open={printerOpen} onClose={closePrinter} title={t('Printer')} wide>
        <Chips value={ptab} onChange={setPtab} items={[['bill', t('Bill printer')], ...(shop?.kot_print ? [['kot', t('Kitchen slip printer')]] : [])]} />
        {ptab === 'bill' && (
          <div>
            <p className="mb-3 text-xs text-muted">{t('For printing bills. The kitchen slip (KOT) printer is set up separately.')}</p>
            {!hasFeature('thermal') && <p className="mb-3 rounded-lg bg-amber-50 p-2 text-xs text-amber-800">{t('Direct thermal printing needs the Pro plan; browser print is always available.')}</p>}
            <form onSubmit={savePrinter} className="space-y-3">
              <DevicePaperSetting fallback={p.paper_width} />
              <div>
                <Select label="Connection" value={p.connection} onChange={(e) => setP({ ...p, connection: e.target.value })}><option value="browser">{t('Browser print')}</option><option value="usb">USB</option><option value="bluetooth">Bluetooth</option><option value="network">{t('Network')}</option></Select>
              </div>
              {(p.connection === 'usb' || p.connection === 'bluetooth') && <SavedPrinter kind={p.connection} />}
              {p.connection === 'network' && <div className="grid grid-cols-2 gap-3"><Input label="Printer IP" value={p.ip_address || ''} onChange={(e) => setP({ ...p, ip_address: e.target.value })} /><Input label="Port" type="number" value={p.port || 9100} onChange={(e) => setP({ ...p, port: e.target.value })} /></div>}
              <label className="flex items-center gap-2 text-sm"><input type="checkbox" checked={!!p.use_escpos} onChange={(e) => setP({ ...p, use_escpos: e.target.checked })} /> {t('Use ESC/POS commands (USB / Bluetooth)')}</label>
              <label className="flex items-center gap-2 text-sm"><input type="checkbox" checked={!!p.show_logo} onChange={(e) => setP({ ...p, show_logo: e.target.checked })} /> {t('Print logo on browser receipts')}</label>
              <Button type="submit" className="w-full">Save bill printer</Button>
            </form>
            <div className="mt-5 border-t border-line pt-4">
              <h4 className="mb-3 font-semibold">{t('Bill language')}</h4>
              <BillLanguageSettings />
            </div>
          </div>
        )}
        {ptab === 'kot' && shop?.kot_print && (
          <div>
            <p className="mb-3 text-xs text-muted">{t('For this device: print the kitchen slip when an order is placed here.')}</p>
            <KotPrintSettings where="order" />
          </div>
        )}
      </Modal>
    </>
  )
}
