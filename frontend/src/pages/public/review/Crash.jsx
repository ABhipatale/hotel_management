import { Component } from 'react'

/** A crash shows a way out instead of a blank page. (The app's own ErrorBoundary would load every translation of the app here.) */
export default class Crash extends Component {
  state = { failed: false }

  static getDerivedStateFromError() { return { failed: true } }

  render() {
    if (!this.state.failed) return this.props.children

    return (
      <div role="alert" className="grid min-h-dvh place-items-center bg-canvas px-6 text-center">
        <div>
          <h1 className="text-xl font-extrabold">Something went wrong</h1>
          <p className="mt-1 text-slate-600">काहीतरी चुकले · कुछ गड़बड़ हो गई</p>
          <button type="button" onClick={() => window.location.reload()} className="mt-6 min-h-13 rounded-2xl bg-brand px-8 font-bold text-white">Reload · पुन्हा उघडा</button>
        </div>
      </div>
    )
  }
}
