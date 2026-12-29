import { useEffect, useState } from 'react'
import { NavLink, Outlet, useLocation, useNavigate } from 'react-router-dom'
import {
  Armchair, BarChart3, Bell, Building2, ChefHat, Clock, Coins, CreditCard, Download, HandCoins, Images, LayoutDashboard, LifeBuoy, LogOut, Package, Plus, Receipt,
  PanelLeftClose, PanelLeftOpen, Settings, ShoppingBag, Split, Store, Tag, Users, UtensilsCrossed, Wallet,
} from 'lucide-react'
import { useAuth } from '../context/AuthContext'
import UpiPrompt from './UpiPrompt'
import LowStockBar from './LowStockBar'
import { useCounter } from '../context/CounterContext'
import CounterSwitch from './CounterSwitch'
import { useConfirm } from '../context/ConfirmContext'
import { useToast } from '../context/ToastContext'
import { usePrintError } from '../lib/usePrintError'
import { useI18n } from '../i18n'
import { tableText, dateKey, today } from '../lib/format'
import { useOrderAlerts } from '../lib/orderAlerts'
import { useKotReadyAlerts } from '../lib/kotAlerts'
import { canPrintForOthers, printUnprintedKot, useUnprintedKots } from '../lib/kotUnprinted'
import { hasUnsent } from '../lib/unsaved'
import OrderAlertBanner from './OrderAlertBanner'
import KotUnprintedBar from './KotUnprintedBar'
import OfflineBar from './OfflineBar'
import LangSwitch from './LangSwitch'
import { usePwaInstall } from '../lib/pwa'
import { useApi } from '../lib/useApi'
import { Avatar, Modal } from './ui'

const ADMIN_NAV = [
  { to: '/admin', icon: LayoutDashboard, label: 'Overview', end: true },
  { to: '/admin/companies', icon: Building2, label: 'Companies' },
  { to: '/admin/pricing', icon: Tag, label: 'Pricing' },
  { to: '/admin/library', icon: Images, label: 'Image library' },
  { to: '/admin/payments', icon: Wallet, label: 'Payments' },
  { to: '/admin/tickets', icon: LifeBuoy, label: 'Support' },
  { to: '/admin/settings', icon: Settings, label: 'Settings' },
]

const TENANT_NAV = [
  { to: '/app', icon: LayoutDashboard, label: 'Home', perm: 'dashboard.view', end: true },
  { to: '/app/counters', icon: Split, label: 'Counters', ownerMulti: true },
  { to: '/app/tables', icon: Armchair, label: 'Tables', perm: 'tables.view' },
  { to: '/app/orders', icon: ShoppingBag, label: 'Orders', perm: 'orders.view' },
  { to: '/app/billing', icon: Receipt, label: 'Bills', perm: 'billing.manage' },
  { to: '/app/kitchen', icon: ChefHat, label: 'Kitchen', perm: 'orders.kitchen', kot: true },
  { to: '/app/menu', icon: UtensilsCrossed, label: 'Menu', perm: 'menu.manage' },
  { to: '/app/inventory', icon: Package, label: 'Inventory', perm: 'inventory.manage' },
  { to: '/app/expenses', icon: Wallet, label: 'Expenses', perm: 'expenses.manage' },
  { to: '/app/change-money', icon: Coins, label: 'Change money', perm: 'expenses.manage', cashFloat: true },
  { to: '/app/reports', icon: BarChart3, label: 'Reports', perm: 'reports.view' },
  { to: '/app/staff', icon: Users, label: 'Staff', perm: 'users.manage' },
  { to: '/app/salary', icon: HandCoins, label: 'Salary', perm: 'users.manage', payroll: true },
  { to: '/app/subscription', icon: CreditCard, label: 'Subscription', perm: 'subscription.manage' },
  { to: '/app/settings', icon: Settings, label: 'Settings', perm: 'settings.manage' },
]

/** Tenant logo (or initial) on a light tile so any logo reads clearly on the teal header / sidebar. */
function Logo({ company, isSuperAdmin, size = 'h-11 w-11' }) {
  const [bad, setBad] = useState(false) // a logo file that fails to load falls back to the initial letter
  const tile = `${size} shrink-0 rounded-2xl`
  if (isSuperAdmin) return <div className={`grid ${tile} place-items-center bg-ivory text-brand`}><Store className="h-5 w-5" strokeWidth={2.3} /></div>
  return company?.logo_url && !bad
    ? <img src={company.logo_url} alt="" decoding="async" onError={() => setBad(true)} className={`${tile} bg-white object-contain p-1`} />
    : <img src="/logo-mark.png" alt="" decoding="async" className={`${tile} object-cover ring-1 ring-white/25`} /> // no logo uploaded: the ABNEXA symbol
}

export default function Layout() {
  const { user, company, can, isSuperAdmin, logout, subscription_expired, subscription } = useAuth()
  const { t, lang } = useI18n()
  const { multi, isOwner, selected } = useCounter()
  const [more, setMore] = useState(false)
  // Tablet / desktop: the left menu can be hidden for a wider page. Remembered on this device.
  const [side, setSide] = useState(() => { try { return localStorage.getItem('hms.sidebar') !== 'hidden' } catch { return true } })
  const toggleSide = () => setSide((v) => { try { localStorage.setItem('hms.sidebar', v ? 'hidden' : 'shown') } catch { /* private mode */ } return !v })
  const nav = useNavigate()
  const loc = useLocation()
  // With the sidebar hidden, a small bottom bar keeps the main pages one tap away (not on New order: its cart needs the room)
  const navOnWide = !side && !loc.pathname.startsWith('/app/order/new')
  // Menu and New order: slim top bar on wide screens (menu button, search, bell, profile) so the dishes get the room
  const compactBar = loc.pathname.startsWith('/app/order/new') || loc.pathname.startsWith('/app/menu')
  const posPage = loc.pathname.startsWith('/app/order/new') // New order uses the whole width and height on wide screens

  useEffect(() => { setMore(false) }, [loc.pathname])

  // Notification bell: orders waiting to be accepted (e.g. QR orders from customers). Light 30s poll.
  const showBell = !isSuperAdmin && can('orders.view')
  const { data: pending } = useApi('/orders', { params: { status: 'pending' }, poll: 30000, skip: !showBell })
  // Orders placed by OTHER people (captains, waiters, QR customers): ring + banner + bell count for owner / billing counter
  const alerts = useOrderAlerts(showBell && can('billing.manage'), selected)
  const onOrdersPage = loc.pathname.startsWith('/app/orders')
  useEffect(() => { if (onOrdersPage) alerts.clearUnseen() }, [onOrdersPage, alerts.unseen]) // eslint-disable-line react-hooks/exhaustive-deps
  const pendingCount = (pending?.length || 0) + alerts.unseen

  // Kitchen tickets (only when KOT is on): tell the waiter / captain / owner the moment a dish is ready
  const toastKot = useToast()
  const kotPrintError = usePrintError('kot')
  useKotReadyAlerts(!isSuperAdmin && !!company?.kot_enabled && company?.kot_screen !== false && (can('orders.create') || can('billing.manage')), (k) => toastKot.success(t('KOT #{n} is ready{where}', { n: k.number, where: k.table ? ` — ${tableText(t, k.table)}` : '' })), selected)

  // "KOT not printed" (platform admin switch, off by default): owner / counter manager / captains see a kitchen slip that a waiter's
  // phone did not print, and print it from here. No second ring for a slip that was part of an order that just rang as a new order
  // (dishes added to it later do ring).
  const unprinted = useUnprintedKots(!isSuperAdmin && canPrintForOthers(company, user), selected, (k) => alerts.ringCovered(k.order_id, k.age))
  const [printingKot, setPrintingKot] = useState(null)
  const printKotAlert = async (k) => {
    if (printingKot) return
    setPrintingKot(k.id)
    try {
      const r = await printUnprintedKot(k.id, company, lang)
      unprinted.close(k.id)
      toastKot.success(r === 'printed' ? t('KOT #{n} printed', { n: k.number }) : t('Already printed or being cooked'))
    } catch (e) {
      kotPrintError(e)
    } finally {
      setPrintingKot(null)
    }
  }

  const doLogout = async () => { await logout(); nav('/login') }

  // Install as an app (PWA): native prompt where the browser supports it, short instructions elsewhere (iPhone Safari…)
  const pwa = usePwaInstall()
  const ask = useConfirm()
  // Tapping the "KOT not printed" alert opens that order on the Orders page (a paid one is under "All today"). On the New order
  // screen it asks first when dishes were picked but not sent, because leaving the page drops them.
  const openKotAlert = async (k) => {
    if (hasUnsent() && !(await ask({ title: 'Leave this order?', message: 'The dishes you picked are not sent yet and will be lost.', confirmText: 'Leave', cancelText: 'Stay here', tone: 'warning' }))) return
    nav('/app/orders', { state: { focusOrder: k.order_id, tab: ['paid', 'cancelled'].includes(k.order?.status) ? 'all' : 'open' } })
  }
  const toast = useToast()
  const doInstall = async () => {
    const r = await pwa.install()
    if (r === 'accepted') toast.success('Installing… find the app on your home screen')
    if (r !== 'manual') return
    await ask({
      title: 'Install this app',
      message: pwa.ios
        ? 'In Safari tap the Share button, then “Add to Home Screen”.'
        : 'Open your browser menu (⋮) and choose “Install app” or “Add to Home screen”.',
      confirmText: 'Got it',
      tone: 'primary',
    })
  }

  // Subscription warning: shown from 3 days before the end date until it expires
  const msLeft = subscription?.ends_at ? new Date(subscription.ends_at) - Date.now() : Infinity
  const daysLeft = Math.ceil(msLeft / 86400000)
  const expiresSoon = msLeft > 0 && daysLeft <= 3
  const endsText = daysLeft <= 1
    ? (dateKey(subscription?.ends_at) === today() ? t('Your subscription ends today.') : t('Your subscription ends tomorrow.'))
    : t('Your subscription ends in {n} days.', { n: daysLeft })
  const roleText = (r) => t(r?.replace('_', ' ') || '')

  const items = isSuperAdmin ? ADMIN_NAV : TENANT_NAV.filter((n) => (n.ownerMulti ? multi && isOwner : n.payroll ? company?.payroll_enabled && can(n.perm) : n.cashFloat ? company?.cash_float_enabled && can(n.perm) : n.kot ? company?.kot_enabled && company?.kot_screen !== false && can(n.perm) : can(n.perm)))
  const canNew = !isSuperAdmin && can('orders.create')

  // Mobile: up to 4 primary tabs around the centre "new order" button. Everything else lives in the
  // account menu that opens from the avatar in the top-right corner.
  const primary = isSuperAdmin ? items.slice(0, 4) : items.filter((i) => ['/app', '/app/tables', '/app/orders', '/app/billing'].includes(i.to) || (i.to === '/app/kitchen' && !can('orders.view'))).slice(0, 4)
  const rest = items.filter((i) => !primary.includes(i))
  const half = canNew ? Math.floor(primary.length / 2) : primary.length // no centre button (e.g. a chef): one group, no empty half
  const left = primary.slice(0, half)
  const right = primary.slice(half)

  const tab = (i) => (
    <NavLink key={i.to} to={i.to} end={i.end} className="group relative flex min-h-14 min-w-0 flex-1 flex-col items-center justify-center gap-0.5 px-0.5 text-center text-[11px] font-bold leading-tight">
      {({ isActive }) => (
        <>
          {/* Coral active indicator */}
          <span className={`absolute left-1/2 top-0 h-[3px] -translate-x-1/2 rounded-full bg-accent transition-all duration-300 ${isActive ? 'w-7 opacity-100' : 'w-0 opacity-0'}`} />
          <i.icon className={`h-[22px] w-[22px] transition group-active:scale-90 ${isActive ? 'text-brand' : 'text-slate-400'}`} strokeWidth={isActive ? 2.5 : 2} />
          <span className={`max-w-full truncate ${isActive ? 'text-brand' : 'text-slate-400'}`}>{t(i.label)}</span>
        </>
      )}
    </NavLink>
  )

  const BellBtn = (
    <button onClick={() => { alerts.clearUnseen(); nav('/app/orders') }} aria-label={pendingCount ? t(pendingCount > 1 ? 'Notifications, {n} new orders' : 'Notifications, {n} new order', { n: pendingCount }) : t('Notifications')} className="relative grid h-11 w-11 shrink-0 place-items-center rounded-full bg-white/10 text-white ring-1 ring-white/20 transition active:scale-90 lg:bg-ivory lg:text-brand lg:ring-0">
      <Bell className="h-5 w-5" />
      {pendingCount > 0 && (
        <span className="absolute -right-0.5 -top-0.5 grid h-5 min-w-5 place-items-center rounded-full bg-accent px-1 text-[10px] font-extrabold text-white ring-2 ring-brand lg:ring-white">
          <span className="animate-ping-soft absolute inset-0 rounded-full bg-accent/60" />
          <span className="relative">{pendingCount > 9 ? '9+' : pendingCount}</span>
        </span>
      )}
    </button>
  )

  return (
    <div className="flex min-h-full" style={unprinted.alerts.length ? { '--kotbar': '3rem' } : undefined}>
      <OrderAlertBanner banners={alerts.banners} onDismiss={alerts.dismiss} onOpen={(o) => { alerts.dismiss(o.id); alerts.clearUnseen(); nav('/app/orders') }} />
      {/* Desktop sidebar — Deep Teal */}
      <aside className={`sticky top-0 hidden h-screen w-64 shrink-0 flex-col bg-brand p-4 text-white ${side ? 'lg:flex' : ''}`}>
        <div className="flex items-center gap-3 rounded-2xl bg-white/10 p-3 ring-1 ring-white/10">
          <Logo company={company} isSuperAdmin={isSuperAdmin} />
          <div className="min-w-0 leading-tight"><div className="truncate font-extrabold">{isSuperAdmin ? 'Hotel SaaS' : company?.name}</div><div className="text-xs text-white/60">{isSuperAdmin ? t('Platform admin') : company?.uid}</div></div>
        </div>
        <nav className="mt-5 flex flex-1 flex-col gap-1 overflow-y-auto [@media(max-height:820px)]:mt-3 [@media(max-height:820px)]:gap-0.5">
          {items.map(({ to, icon: Icon, label, end }) => (
            <NavLink key={to} to={to} end={end} className={({ isActive }) => `relative flex items-center gap-3 rounded-2xl px-3.5 py-3 [@media(max-height:820px)]:py-2 text-sm font-bold transition ${isActive ? 'bg-white/15 text-white' : 'text-white/70 hover:bg-white/10 hover:text-white'}`}>
              {({ isActive }) => (
                <>
                  {isActive && <span className="absolute left-0 top-1/2 h-6 w-1 -translate-y-1/2 rounded-r-full bg-accent" />}
                  <Icon className="h-[18px] w-[18px]" /> {t(label)}
                </>
              )}
            </NavLink>
          ))}
        </nav>
        <LangSwitch tone="dark" className="mt-4 w-full justify-between" />
        <div className="mt-4 flex items-center gap-3 border-t border-white/15 pt-4">
          <Avatar name={user?.name} className="!bg-ivory !text-brand !ring-0" />
          <div className="min-w-0 flex-1 leading-tight"><div className="truncate text-sm font-bold">{user?.name}</div><div className="text-xs capitalize text-white/60">{roleText(user?.role)}</div></div>
          <button onClick={doLogout} className="grid h-10 w-10 place-items-center rounded-xl text-white/70 transition hover:bg-white/10 hover:text-white" aria-label={t('Log out')}><LogOut className="h-[18px] w-[18px]" /></button>
        </div>
        {!pwa.installed && (
          <button onClick={doInstall} className="mt-3 flex min-h-11 w-full items-center justify-center gap-2 rounded-xl bg-white/15 px-3 text-sm font-bold text-white transition hover:bg-white/25">
            <Download className="h-[18px] w-[18px]" /> {t('Install app')}
          </button>
        )}
      </aside>

      <div className="flex min-w-0 flex-1 flex-col">
        {/* App bar: Deep Teal on phones, clean white on desktop */}
        <header className="pt-[env(safe-area-inset-top)] sticky top-0 z-30 bg-brand text-white lg:bg-white! lg:text-ink! lg:ring-1 lg:ring-line">
          <div className={`flex items-center gap-3 px-4 py-3 lg:px-8 ${compactBar ? 'lg:py-2' : ''}`}>
            <button onClick={toggleSide} aria-label={side ? t('Hide menu') : t('Show menu')} title={side ? t('Hide menu') : t('Show menu')} className="hidden h-11 w-11 shrink-0 place-items-center rounded-xl bg-ivory text-brand ring-1 ring-line transition hover:bg-brand-soft active:scale-95 lg:grid">
              {side ? <PanelLeftClose className="h-5 w-5" /> : <PanelLeftOpen className="h-5 w-5" />}
            </button>
            <div className={`${posPage ? 'hidden lg:hidden' : ''} ${side || compactBar ? 'lg:hidden' : ''}`}><Logo company={company} isSuperAdmin={isSuperAdmin} /></div>
            <div className={`min-w-0 flex-1 leading-tight ${posPage ? 'hidden' : ''} ${side || compactBar ? 'lg:hidden' : ''}`}>
              <div className="hidden truncate text-[17px] font-extrabold tracking-tight lg:block">{isSuperAdmin ? 'Hotel SaaS' : company?.name}</div>
              <div className={`truncate text-sm font-semibold text-white/90 lg:text-xs lg:font-medium lg:text-muted ${!isSuperAdmin && multi ? 'hidden lg:block' : ''}`}>{t('Hi, {name}', { name: user?.name?.split(' ')[0] })} · <span className="capitalize">{roleText(user?.role)}</span></div>
              {!isSuperAdmin && multi && <div className="lg:hidden"><CounterSwitch compact dark /></div>}
            </div>
            {posPage && <div id="topbar-phone" className="min-w-0 flex-1 lg:hidden" />}
            {compactBar && <div id="topbar-search" className="hidden min-w-0 flex-1 lg:block" />}
            <div className={`hidden min-w-0 lg:block ${compactBar ? 'shrink-0' : 'flex-1'}`}><CounterSwitch /></div>
            {showBell && BellBtn}
            <button onClick={() => setMore(true)} aria-label={t('Account menu')} className={side && !compactBar ? 'lg:hidden' : ''}><Avatar name={user?.name} className="!bg-ivory !text-brand !ring-0" /></button>
          </div>
          <KotUnprintedBar kots={unprinted.alerts} onOpen={can('orders.view') ? openKotAlert : null} onPrint={printKotAlert} onClose={unprinted.close} printing={printingKot} />
        </header>

        {!isSuperAdmin && <OfflineBar />}
        {!isSuperAdmin && company?.recipe_stock_enabled && can('inventory.manage') && <LowStockBar />}

        {!isSuperAdmin && subscription_expired && (
          <div className="bg-rose-600 px-4 py-2.5 text-center text-sm font-medium text-white">{t('Subscription expired — read-only.')} {can('subscription.manage') ? <NavLink to="/app/subscription" className="font-extrabold underline">{t('Renew')}</NavLink> : <span className="font-bold">{t('Please ask the owner to renew.')}</span>}</div>
        )}
        {/* Heads-up banner during the last 3 days before the subscription ends */}
        {!isSuperAdmin && !subscription_expired && expiresSoon && (
          <div role="status" className="flex items-center justify-center gap-2 bg-accent px-4 py-2 text-center text-[13px] font-bold text-white">
            <Clock className="h-4 w-4 shrink-0" />
            <span>{endsText}</span>
            {can('subscription.manage') ? <NavLink to="/app/subscription" className="shrink-0 rounded-full bg-white/20 px-3 py-1 text-xs font-extrabold underline-offset-2 hover:underline">{t('Renew now')}</NavLink> : <span className="font-medium opacity-90">{t('Ask the owner to renew.')}</span>}
          </div>
        )}

        <main className={`mx-auto w-full min-w-0 flex-1 px-4 py-5 pb-36 sm:px-6 ${posPage ? 'max-w-none lg:px-3 lg:py-2' : side ? 'max-w-7xl lg:px-8' : 'max-w-none lg:px-6'} ${navOnWide ? '' : 'lg:pb-8'}`}>
          <div key={`${loc.pathname}|${selected}`} className="animate-page"><Outlet /></div>
          <UpiPrompt />
        </main>
      </div>

      {/* Bottom navigation (phones & small tablets): white bar, teal active icon, coral indicator + FAB */}
      <nav aria-label={t('Primary')} className={`pointer-events-none fixed inset-x-0 bottom-0 z-40 px-3 pb-[max(env(safe-area-inset-bottom),0.75rem)] ${navOnWide ? '' : 'lg:hidden'}`}>
        <div className="pointer-events-auto mx-auto flex max-w-md items-end md:max-w-xl rounded-[1.25rem] bg-white px-2 shadow-float ring-1 ring-line">
          {/* Two equal-width groups keep the New Order button exactly centred, whatever the tab count */}
          <div className="flex min-w-0 flex-1">{left.map(tab)}</div>
          {canNew && (
            <div className="flex w-20 shrink-0 justify-center">
              <button onClick={() => nav('/app/order/new')} aria-label={t('New order')} className="-mt-7 grid h-16 w-16 place-items-center rounded-full bg-accent text-white shadow-[0_12px_24px_-8px_rgb(255_104_69/.8)] ring-[5px] ring-white transition active:scale-90">
                <Plus className="h-8 w-8" strokeWidth={2.6} />
              </button>
            </div>
          )}
          {right.length > 0 && <div className="flex min-w-0 flex-1">{right.map(tab)}</div>}
        </div>
      </nav>

      <Modal open={more} onClose={() => setMore(false)} title="Menu">
        <div className="grid grid-cols-3 gap-3">
          {rest.map(({ to, icon: Icon, label }) => (
            <NavLink key={to} to={to} className="flex min-h-[6.5rem] flex-col items-center justify-center gap-2.5 rounded-[1.25rem] bg-canvas px-2 py-4 text-center text-xs font-bold text-slate-700 ring-1 ring-line transition active:scale-95">
              <span className="grid h-12 w-12 place-items-center rounded-2xl bg-white text-brand shadow-card"><Icon className="h-5 w-5" strokeWidth={2.2} /></span>{t(label)}
            </NavLink>
          ))}
        </div>
        <div className="mt-5 flex justify-center"><LangSwitch /></div>
        <div className="mt-4 flex items-center gap-3 rounded-[1.25rem] bg-canvas p-3.5 ring-1 ring-line">
          <Avatar name={user?.name} size="lg" className="!bg-brand !ring-0" />
          <div className="min-w-0 flex-1 leading-tight"><div className="truncate font-bold">{user?.name}</div><div className="truncate text-xs text-muted">{user?.email}</div></div>
          <button onClick={doLogout} className="flex min-h-11 items-center gap-1.5 rounded-2xl bg-white px-3.5 text-sm font-bold text-rose-600 shadow-card transition active:scale-95"><LogOut className="h-4 w-4" /> {t('Log out')}</button>
        </div>
        {!pwa.installed && (
          <button onClick={doInstall} className="mt-3 flex min-h-12 w-full items-center justify-center gap-2 rounded-2xl bg-brand px-4 text-sm font-extrabold text-white shadow-card transition active:scale-[0.98]">
            <Download className="h-5 w-5" strokeWidth={2.4} /> {t('Install app')}
          </button>
        )}
      </Modal>
    </div>
  )
}
