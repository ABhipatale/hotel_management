import { useEffect, useRef, useState } from 'react'
import { api, isNetworkError } from './api'
import { tr } from '../i18n'

let scriptPromise
function loadCheckout() {
  if (window.Razorpay) return Promise.resolve()
  scriptPromise ||= new Promise((resolve, reject) => {
    const s = document.createElement('script')
    s.src = 'https://checkout.razorpay.com/v1/checkout.js'
    s.onload = resolve
    s.onerror = () => { scriptPromise = null; reject(new Error(tr('Could not load the payment window. Check your internet connection.'))) }
    document.head.appendChild(s)
  })
  return scriptPromise
}

const sleep = (ms) => new Promise((resolve) => setTimeout(resolve, ms))

/** Asks the backend to check Razorpay for pending orders (or one specific order_id). */
export async function checkSubscriptionPayment(orderId = null) {
  const { data } = await api.post('/subscription/check', orderId ? { order_id: orderId } : {})
  return data
}

async function confirmWithRetry(payload) {
  const delays = [1200, 2400]
  let lastErr
  for (let i = 0; i <= delays.length; i++) {
    try {
      const { data } = await api.post('/subscription/confirm', payload)
      return data
    } catch (e) {
      lastErr = e
      const retryable = isNetworkError(e) || (e?.response?.status >= 500)
      if (!retryable) throw e
      if (i < delays.length) await sleep(delays[i])
    }
  }

  // Last try via server-side check before showing the confirming state
  try {
    const res = await checkSubscriptionPayment(payload.order_id)
    if (res?.activated && res?.subscription) return res.subscription
  } catch { /* keep going to confirming state */ }

  const err = new Error(tr('Confirming your payment — please do not pay again.'))
  err.confirming = true
  err.orderId = payload.order_id
  err.cause = lastErr
  throw err
}

/**
 * Buys / renews a subscription.
 * Resolves with the subscription when paid, or null when the customer closed the payment window.
 * Throws on errors (or an error with `confirming: true` when network dropped right after paying).
 */
export async function purchase(cycle, onState = null) {
  const { data: co } = await api.post('/subscription/checkout', { billing_cycle: cycle })

  if (co.mode === 'free' || co.mode === 'already_paid') {
    return co.subscription
  }

  if (co.mode === 'simulated') {
    const { data } = await api.post('/subscription/confirm', { order_id: co.order_id })
    return data
  }

  await loadCheckout()
  const result = await new Promise((resolve) => {
    let settled = false
    const finish = (v) => { if (!settled) { settled = true; resolve(v) } }
    const rz = new window.Razorpay({
      key: co.key_id,
      order_id: co.order_id,
      amount: co.amount_paise,
      currency: co.currency,
      name: co.name,
      description: co.description,
      prefill: co.prefill,
      theme: { color: '#17645F' },
      handler: (resp) => finish(resp),
      modal: { ondismiss: () => finish(null) },
    })
    // Do not reject on payment.failed — Razorpay's popup stays open so the user can retry in the same window.
    rz.open()
  })

  if (!result) {
    // Check once on dismiss in case UPI completed right before the window closed / app switched.
    try {
      const res = await checkSubscriptionPayment(co.order_id)
      if (res?.activated && res?.subscription) return res.subscription
    } catch { /* silent: user simply cancelled */ }
    return null
  }

  onState?.('confirming', result.razorpay_order_id || co.order_id)
  return await confirmWithRetry({
    order_id: result.razorpay_order_id,
    razorpay_payment_id: result.razorpay_payment_id,
    razorpay_signature: result.razorpay_signature,
  })
}

/** Recovers missed payments silently on mount / app return, and tracks the post-checkout confirming state. */
export function usePaymentRecovery({ enabled = true, onActivated }) {
  const [confirming, setConfirming] = useState(null) // null | { orderId, manual }
  const [checking, setChecking] = useState(false)
  const onActivatedRef = useRef(onActivated)
  const orderIdRef = useRef(null)

  useEffect(() => {
    onActivatedRef.current = onActivated
    orderIdRef.current = confirming?.orderId || null
  })

  useEffect(() => {
    if (!enabled) return
    const alive = { current: true }
    const run = (orderId = null) => {
      checkSubscriptionPayment(orderId)
        .then((res) => {
          if (alive.current && res?.activated) {
            setConfirming(null)
            onActivatedRef.current?.()
          }
        })
        .catch(() => {})
    }
    run()
    const onVisible = () => {
      if (document.visibilityState === 'visible') run(orderIdRef.current)
    }
    const onOnline = () => run(orderIdRef.current)
    document.addEventListener('visibilitychange', onVisible)
    window.addEventListener('online', onOnline)
    return () => {
      alive.current = false
      document.removeEventListener('visibilitychange', onVisible)
      window.removeEventListener('online', onOnline)
    }
  }, [enabled])

  const checkNow = async () => {
    setChecking(true)
    try {
      const res = await checkSubscriptionPayment(confirming?.orderId || null)
      if (res?.activated) {
        setConfirming(null)
        await onActivatedRef.current?.()
        return true
      }
    } catch { /* caller shows gentle feedback */ } finally {
      setChecking(false)
    }
    return false
  }

  return { confirming, setConfirming, checking, checkNow }
}
