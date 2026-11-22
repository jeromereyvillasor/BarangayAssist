import { useState } from 'react'
import { Link, NavLink, useLocation } from 'react-router-dom'
import { Menu, X } from 'lucide-react'
import { ButtonLink } from '../common/Button'
import { Container } from '../common/Container'
import { useAuthStore } from '../../store/authStore'
import { cn } from '../../utils/cn'
import { BrandMark } from './BrandMark'

const sectionLinks = [
  { to: '/#about', label: 'About' },
  { to: '/#how-it-works', label: 'How It Works' },
  { to: '/#concerns', label: 'Citizen Concerns' },
  { to: '/#event-requests', label: 'Event Suggestions' },
  { to: '/#contact', label: 'Contact' },
]

const navLinkClass = 'text-sm font-medium text-ink no-underline hover:text-brand'

export function SiteHeader() {
  const [open, setOpen] = useState(false)
  const location = useLocation()
  const signedIn = useAuthStore((s) => s.status === 'authenticated')
  const staffLink = signedIn ? { to: '/staff', label: 'Staff Dashboard' } : { to: '/login', label: 'Staff Login' }

  return (
    <header className="border-b border-line bg-surface">
      <div className="bg-brand text-white">
        <Container className="flex h-8 items-center justify-between text-xs">
          <span>Municipality of Bongabong, Oriental Mindoro</span>
          <span className="hidden text-white/75 sm:inline">Citizen Concern and Barangay Event Suggestion Services</span>
        </Container>
      </div>

      <Container className="flex h-16 items-center justify-between gap-6">
        <BrandMark />

        <nav aria-label="Main" className="hidden items-center gap-6 lg:flex">
          <NavLink to="/" end className={({ isActive }) => cn(navLinkClass, isActive && !location.hash && 'text-brand')}>
            Home
          </NavLink>
          {sectionLinks.map((link) => (
            <Link key={link.to} to={link.to} className={cn(navLinkClass, location.pathname === '/' && location.hash === link.to.slice(1) && 'text-brand')}>
              {link.label}
            </Link>
          ))}
        </nav>

        <div className="hidden items-center gap-2 lg:flex">
          <ButtonLink to={staffLink.to} variant="secondary" size="sm">
            {staffLink.label}
          </ButtonLink>
        </div>

        <button
          type="button"
          className="rounded-sm p-2 text-ink hover:bg-subtle lg:hidden"
          aria-expanded={open}
          aria-controls="mobile-nav"
          aria-label={open ? 'Close menu' : 'Open menu'}
          onClick={() => setOpen((v) => !v)}
        >
          {open ? <X size={20} /> : <Menu size={20} />}
        </button>
      </Container>

      {open && (
        <nav
          id="mobile-nav"
          aria-label="Main"
          className="border-t border-line lg:hidden"
          onClick={(e) => (e.target as HTMLElement).closest('a') && setOpen(false)}
        >
          <Container className="flex flex-col py-2">
            <Link to="/" className="py-2.5 text-[15px] text-ink no-underline">
              Home
            </Link>
            {sectionLinks.map((link) => (
              <Link key={link.to} to={link.to} className="py-2.5 text-[15px] text-ink no-underline">
                {link.label}
              </Link>
            ))}
            <Link to={staffLink.to} className="border-t border-line py-3 text-[15px] font-medium text-brand no-underline">
              {staffLink.label}
            </Link>
          </Container>
        </nav>
      )}
    </header>
  )
}
