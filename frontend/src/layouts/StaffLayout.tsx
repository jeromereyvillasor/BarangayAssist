import { useState } from 'react'
import { Link, NavLink, Outlet, useNavigate } from 'react-router-dom'
import { Menu, X } from 'lucide-react'
import { Button } from '../components/common/Button'
import { BrandMark } from '../components/layout/BrandMark'
import { toast } from '../store/toastStore'
import { useAuthStore } from '../store/authStore'
import type { RoleKey } from '../types/auth'
import { cn } from '../utils/cn'
import { roleLabels } from '../utils/labels'

interface NavItem {
  to: string
  label: string
  roles: RoleKey[]
}

interface NavGroup {
  label: string
  items: NavItem[]
}

const STAFF: RoleKey[] = ['administrator', 'authorized_personnel', 'assigned_personnel']
const ADMIN: RoleKey[] = ['administrator']
const REVIEWERS: RoleKey[] = ['administrator', 'authorized_personnel']

/** Only modules that exist are listed; entries are added as each phase is delivered. */
const navGroups: NavGroup[] = [
  {
    label: 'Staff workspace',
    items: [
      { to: '/staff', label: 'Dashboard', roles: STAFF },
      { to: '/staff/concerns', label: 'Citizen Concerns', roles: STAFF },
      { to: '/staff/event-requests', label: 'Event Suggestions', roles: REVIEWERS },
    ],
  },
  {
    // Shown to administrators only; the server enforces the same rule on every request.
    label: 'Configuration',
    items: [
      { to: '/staff/admin/offices', label: 'Offices', roles: ADMIN },
      { to: '/staff/admin/accounts', label: 'Staff Accounts', roles: ADMIN },
      { to: '/staff/admin/personnel', label: 'Personnel', roles: ADMIN },
      { to: '/staff/admin/routing', label: 'Routing Destinations', roles: ADMIN },
      { to: '/staff/admin/categories', label: 'Concern Categories', roles: ADMIN },
      { to: '/staff/admin/barangays', label: 'Barangays', roles: ADMIN },
    ],
  },
]

const navLinkClass = ({ isActive }: { isActive: boolean }) =>
  cn(
    'block border-l-[3px] px-4 py-2 text-sm font-medium no-underline transition-colors',
    isActive ? 'border-brand bg-brand-soft text-brand' : 'border-transparent text-ink hover:bg-subtle',
  )

export function StaffLayout() {
  const { user, logout, hasRole } = useAuthStore()
  const navigate = useNavigate()
  const [menuOpen, setMenuOpen] = useState(false)
  const [signingOut, setSigningOut] = useState(false)

  const visibleGroups = navGroups
    .map((group) => ({ ...group, items: group.items.filter((item) => hasRole(...item.roles)) }))
    .filter((group) => group.items.length > 0)

  async function handleSignOut() {
    setSigningOut(true)
    try {
      await logout()
      toast.info('You have signed out.')
    } finally {
      setSigningOut(false)
      navigate('/login', { replace: true })
    }
  }

  const nav = (
    <nav aria-label="Staff" onClick={(e) => (e.target as HTMLElement).closest('a') && setMenuOpen(false)} className="space-y-5">
      {visibleGroups.map((group) => (
        <div key={group.label}>
          <p className="text-eyebrow mb-2 px-4 text-ink-muted">{group.label}</p>
          <ul className="space-y-0.5">
            {group.items.map((item) => (
              <li key={item.to}>
                <NavLink to={item.to} end={item.to === '/staff'} className={navLinkClass}>
                  {item.label}
                </NavLink>
              </li>
            ))}
          </ul>
        </div>
      ))}
    </nav>
  )

  return (
    <div className="flex min-h-screen flex-col bg-canvas lg:flex-row">
      {/* Sidebar (desktop) */}
      <aside className="hidden w-64 shrink-0 flex-col border-r border-line bg-surface lg:flex">
        <div className="flex h-16 items-center border-b border-line px-4">
          <BrandMark />
        </div>
        <div className="flex-1 py-4">
          {nav}
        </div>
        <div className="border-t border-line px-4 py-3 text-sm">
          <Link to="/" className="text-ink-muted no-underline hover:text-brand">
            View public site
          </Link>
        </div>
      </aside>

      <div className="flex min-w-0 flex-1 flex-col">
        {/* Top bar */}
        <header className="border-b border-line bg-surface">
          <div className="h-1 bg-brand lg:hidden" aria-hidden="true" />
          <div className="flex h-16 items-center justify-between gap-4 px-4 sm:px-6">
            <div className="flex items-center gap-3 lg:hidden">
              <button
                type="button"
                className="rounded-sm p-2 text-ink hover:bg-subtle"
                aria-expanded={menuOpen}
                aria-controls="staff-mobile-nav"
                aria-label={menuOpen ? 'Close menu' : 'Open menu'}
                onClick={() => setMenuOpen((v) => !v)}
              >
                {menuOpen ? <X size={20} /> : <Menu size={20} />}
              </button>
              <BrandMark compact />
            </div>
            <p className="hidden text-sm text-ink-muted lg:block">Municipality of Bongabong, Oriental Mindoro</p>

            <div className="flex items-center gap-4">
              {user && (
                <div className="hidden text-right leading-tight sm:block">
                  <p className="text-sm font-medium">{user.full_name}</p>
                  <p className="text-xs text-ink-muted">{roleLabels[user.role.role_key]}</p>
                </div>
              )}
              <Button variant="secondary" size="sm" onClick={() => void handleSignOut()} loading={signingOut}>
                Sign out
              </Button>
            </div>
          </div>
        </header>

        {menuOpen && (
          <div id="staff-mobile-nav" className="border-b border-line bg-surface py-2 lg:hidden">
            {user && (
              <p className="px-4 pb-2 text-sm text-ink-muted sm:hidden">
                {user.full_name} · {roleLabels[user.role.role_key]}
              </p>
            )}
            {nav}
            <Link to="/" className="mt-1 block px-4 py-2 text-sm text-ink-muted no-underline">
              View public site
            </Link>
          </div>
        )}

        <main id="main" className="flex-1 px-4 py-8 sm:px-6 lg:px-10">
          <Outlet />
        </main>
      </div>
    </div>
  )
}
