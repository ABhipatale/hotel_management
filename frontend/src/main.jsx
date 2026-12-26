import { StrictMode } from 'react'
import { createRoot } from 'react-dom/client'
import './index.css'

// Customers who scan a review QR or tap an NFC card get a small page of their own; everybody else gets the app.
const isReview = /^\/(review|nfc)(\/|$)/.test(window.location.pathname)

if (!isReview && import.meta.env.PROD && 'serviceWorker' in navigator) {
  window.addEventListener('load', () => { navigator.serviceWorker.register('/sw.js', { scope: '/' }) })
}

;(isReview ? import('./ReviewApp.jsx') : import('./App.jsx')).then(({ default: Root }) => {
  createRoot(document.getElementById('root')).render(
    <StrictMode>
      <Root />
    </StrictMode>,
  )
})
