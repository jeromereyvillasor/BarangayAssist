import { Link } from 'react-router-dom'
import { Container } from '../common/Container'
import { BrandMark } from './BrandMark'

const footerLinkClass = 'text-white/80 no-underline hover:text-white hover:underline'

export function SiteFooter() {
  return (
    <footer className="mt-auto bg-brand text-white">
      <Container className="grid gap-10 py-12 md:grid-cols-[1.4fr_1fr_1fr]">
        <div>
          <BrandMark inverted />
          <p className="mt-4 max-w-sm text-sm text-white/75">
            A web-based citizen concern and barangay event suggestion management system with AI-assisted classification and routing for the
            Municipality of Bongabong, Oriental Mindoro.
          </p>
        </div>

        <div>
          <h2 className="text-eyebrow text-white/60">Residents</h2>
          <ul className="mt-3 space-y-2 text-sm">
            <li><Link to="/concerns/submit" className={footerLinkClass}>Submit a Concern</Link></li>
            <li><Link to="/concerns/track" className={footerLinkClass}>Track a Concern</Link></li>
            <li><Link to="/event-requests/submit" className={footerLinkClass}>Submit an Event Suggestion</Link></li>
            <li><Link to="/event-requests/track" className={footerLinkClass}>Track an Event Suggestion</Link></li>
          </ul>
        </div>

        <div>
          <h2 className="text-eyebrow text-white/60">Personnel</h2>
          <ul className="mt-3 space-y-2 text-sm">
            <li><Link to="/login" className={footerLinkClass}>Staff Login</Link></li>
            <li><Link to="/#about" className={footerLinkClass}>About the System</Link></li>
          </ul>
        </div>
      </Container>

      <div className="border-t border-white/15">
        <Container className="flex flex-col gap-1 py-4 text-xs text-white/65 sm:flex-row sm:justify-between">
          <span>Local Government Unit of Bongabong, Oriental Mindoro</span>
          <span>Academic prototype · Mindoro State University – Bongabong Campus</span>
        </Container>
      </div>
    </footer>
  )
}
