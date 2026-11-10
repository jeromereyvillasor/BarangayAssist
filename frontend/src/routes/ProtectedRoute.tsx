import { useEffect, type ReactNode } from 'react'
import { Navigate, useLocation } from 'react-router-dom'
import { Button, ButtonLink } from '../components/common/Button'
import { Spinner } from '../components/common/Spinner'
import { Alert } from '../components/feedback/Alert'
import { useAuthStore } from '../store/authStore'
import { STAFF_ROLES, type RoleKey } from '../types/auth'

interface ProtectedRouteProps {
  /** Roles allowed to view this route. The server enforces the same rules on every API call. */
  roles: RoleKey[]
  children: ReactNode
}

function FullPageMessage({ children }: { children: ReactNode }) {
  return <div className="flex min-h-screen items-center justify-center bg-canvas px-4">{children}</div>
}

export function ProtectedRoute({ roles, children }: ProtectedRouteProps) {
  const { status, errorMessage, initialize, refresh, hasRole } = useAuthStore()
  const location = useLocation()

  useEffect(() => {
    void initialize()
  }, [initialize])

  if (status === 'unknown') {
    return (
      <FullPageMessage>
        <p className="flex items-center gap-2 text-sm text-ink-muted">
          <Spinner size="sm" className="text-brand" /> Checking your session
        </p>
      </FullPageMessage>
    )
  }

  if (status === 'error') {
    return (
      <FullPageMessage>
        <Alert tone="danger" title="Your session could not be checked." className="w-full max-w-md">
          <p>{errorMessage}</p>
          <Button variant="secondary" size="sm" className="mt-3" onClick={() => void refresh()}>
            Try again
          </Button>
        </Alert>
      </FullPageMessage>
    )
  }

  if (status === 'guest') {
    const redirect = encodeURIComponent(location.pathname + location.search)
    return <Navigate to={`/login?redirect=${redirect}`} replace />
  }

  if (!hasRole(...roles)) {
    // Staff who lack this page's role are already inside the staff workspace
    // (e.g. Authorized Personnel opening a configuration page): send them back
    // to their dashboard. Anyone else returns to the public site.
    const isStaff = hasRole(...STAFF_ROLES)
    return (
      <div className="flex min-h-[60vh] items-center justify-center px-4 py-10">
        <div className="w-full max-w-md border border-line bg-surface p-6">
          <p className="text-eyebrow text-brand">Access restricted</p>
          <h1 className="text-heading mt-1">You do not have access to this page</h1>
          <p className="mt-2 text-sm text-ink-muted">Your account role does not include this part of the staff workspace.</p>
          <ButtonLink to={isStaff ? '/staff' : '/'} variant="secondary" className="mt-5">
            {isStaff ? 'Back to dashboard' : 'Return to the public site'}
          </ButtonLink>
        </div>
      </div>
    )
  }

  return children
}
