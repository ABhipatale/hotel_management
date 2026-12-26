import { lazy, Suspense } from 'react'
import { BrowserRouter, Route, Routes } from 'react-router-dom'
import Crash from './pages/public/review/Crash'
import { ReviewLang } from './pages/public/review/lang'
import { PageLoading, Shell } from './pages/public/review/parts'

const Finder = lazy(() => import('./pages/public/review/Finder'))
const ReviewPage = lazy(() => import('./pages/public/review/ReviewPage'))

/** The customer's side of NFC & AI Google Reviews: no login, no menu, nothing of the main app is loaded. */
export default function ReviewApp() {
  return (
    <Crash>
      <BrowserRouter>
        <ReviewLang>
          <Suspense fallback={<Shell><PageLoading /></Shell>}>
            <Routes>
              <Route path="/review/:slug" element={<ReviewPage />} />
              <Route path="/nfc/:token" element={<ReviewPage />} />
              <Route path="*" element={<Finder />} />
            </Routes>
          </Suspense>
        </ReviewLang>
      </BrowserRouter>
    </Crash>
  )
}
