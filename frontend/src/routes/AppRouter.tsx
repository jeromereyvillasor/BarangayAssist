import { lazy, Suspense, type ReactNode } from 'react'
import { createBrowserRouter, RouterProvider, type RouteObject } from 'react-router-dom'
import { Spinner } from '../components/common/Spinner'
import { PublicLayout } from '../layouts/PublicLayout'
import { StaffLayout } from '../layouts/StaffLayout'
import { LoginPage } from '../pages/auth/LoginPage'
import { ConcernSubmitPage } from '../pages/concerns/ConcernSubmitPage'
import { ConcernTrackPage } from '../pages/concerns/ConcernTrackPage'
import { ConcernDetailPage } from '../pages/personnel/concerns/ConcernDetailPage'
import { ConcernListPage } from '../pages/personnel/concerns/ConcernListPage'
import { DashboardPage } from '../pages/personnel/DashboardPage'
import { DesignSystemPage } from '../pages/public/DesignSystemPage'
import { LandingPage } from '../pages/public/LandingPage'
import { ModulePendingPage } from '../pages/public/ModulePendingPage'
import { NotFoundPage } from '../pages/public/NotFoundPage'
import { STAFF_ROLES } from '../types/auth'
import { ProtectedRoute } from './ProtectedRoute'

const publicRoutes: RouteObject[] = [
  { index: true, element: <LandingPage /> },
  { path: 'concerns/submit', element: <ConcernSubmitPage /> },
  { path: 'concerns/track', element: <ConcernTrackPage /> },
  {
    path: 'event-requests/submit',
    element: <ModulePendingPage title="Submit a Barangay Event Request" description="Request the evaluation of a planned barangay event or activity." phase="Phase 7 (Event Request Management)" />,
  },
  {
    path: 'event-requests/track',
    element: <ModulePendingPage title="Track an Event Request" description="Check the status and recorded decision of an event request." phase="Phase 7 (Event Request Management)" />,
  },
  { path: 'login', element: <LoginPage /> },
  ...(import.meta.env.DEV ? [{ path: 'design-system', element: <DesignSystemPage /> }] : []),
  { path: '*', element: <NotFoundPage /> },
]

/*
 * Configuration pages are loaded on demand: only administrators use them, so
 * their code stays out of the bundle every resident and staff member loads.
 */
const OfficesPage = lazy(() => import('../pages/admin/OfficesPage').then((m) => ({ default: m.OfficesPage })))
const StaffAccountsPage = lazy(() => import('../pages/admin/StaffAccountsPage').then((m) => ({ default: m.StaffAccountsPage })))
const PersonnelPage = lazy(() => import('../pages/admin/PersonnelPage').then((m) => ({ default: m.PersonnelPage })))
const RoutingDestinationsPage = lazy(() => import('../pages/admin/RoutingDestinationsPage').then((m) => ({ default: m.RoutingDestinationsPage })))
const CategoriesPage = lazy(() => import('../pages/admin/CategoriesPage').then((m) => ({ default: m.CategoriesPage })))
const BarangaysPage = lazy(() => import('../pages/admin/BarangaysPage').then((m) => ({ default: m.BarangaysPage })))

function PageLoading() {
  return (
    <p className="flex items-center gap-2 text-sm text-ink-muted">
      <Spinner size="sm" className="text-brand" /> Loading page
    </p>
  )
}

/**
 * Configuration pages: administrators only (the API enforces the same rule).
 * The role check runs before Suspense, so a page's code is only requested for administrators.
 */
const adminOnly = (element: ReactNode) => (
  <ProtectedRoute roles={['administrator']}>
    <Suspense fallback={<PageLoading />}>{element}</Suspense>
  </ProtectedRoute>
)

const staffRoutes: RouteObject[] = [
  { index: true, element: <DashboardPage /> },
  { path: 'concerns', element: <ConcernListPage /> },
  { path: 'concerns/:concernId', element: <ConcernDetailPage /> },
  { path: 'admin/offices', element: adminOnly(<OfficesPage />) },
  { path: 'admin/accounts', element: adminOnly(<StaffAccountsPage />) },
  { path: 'admin/personnel', element: adminOnly(<PersonnelPage />) },
  { path: 'admin/routing', element: adminOnly(<RoutingDestinationsPage />) },
  { path: 'admin/categories', element: adminOnly(<CategoriesPage />) },
  { path: 'admin/barangays', element: adminOnly(<BarangaysPage />) },
]

const router = createBrowserRouter([
  { path: '/', element: <PublicLayout />, children: publicRoutes },
  {
    path: '/staff',
    element: (
      <ProtectedRoute roles={STAFF_ROLES}>
        <StaffLayout />
      </ProtectedRoute>
    ),
    children: staffRoutes,
  },
])

export function AppRouter() {
  return <RouterProvider router={router} />
}
