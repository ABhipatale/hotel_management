// "Share your experience" QR on the bill: opens this business's own review page. The server sends `review_qr` only when the owner
// switched it on (Google Reviews -> QR on bills), so every other bill stays exactly as it was.
import { upiLink } from './upiQr'

const TEXT = {
  en: 'Scan to share your experience.',
  mr: 'तुमचा अनुभव शेअर करण्यासाठी स्कॅन करा.',
  hi: 'अपना अनुभव साझा करने के लिए स्कैन करें।',
}

/**
 * { url, text } or null. A bill with a UPI payment QR gets no second QR: the customer could scan the wrong one, and the bill stays short.
 * `billLang` is used when the owner's choice is 'auto'; `plain` = the printer has only English letters (Fast text bill).
 */
export function reviewInvite(company, bill, billLang = 'en', plain = false) {
  const qr = company?.review_qr
  if (!qr?.url || !bill || bill.status === 'void' || bill.status === 'cancelled' || upiLink(company, bill)) return null
  const lang = plain ? 'en' : qr.language && qr.language !== 'auto' ? qr.language : billLang
  return { url: qr.url, text: TEXT[lang] || TEXT.en }
}
