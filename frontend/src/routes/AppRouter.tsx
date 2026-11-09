import { lazy, Suspense, type ReactNode } from 'react'
import { createBrowserRouter, RouterProvider, type RouteObject } from 'react-router-dom'
import { Spinner } from '../components/common/Spinner'
import { PublicLayout } from '../layouts/PublicLayout'
import { StaffLayout } from '../layouts/StaffLayout'
import { LoginPage } from '../pages/auth/LoginPage'
import { ConcernSubmitPage } from '../pages/concerns/ConcernSubmitPage'
import { ConcernTrackPage } from '../pages/concerns/ConcernTrackPage'
import { EventRequestSubmitPage } from '../pages/event-requests/EventRequestSubmitPage'
import { EventRequestTrackPage } from '../pages/event-requests/EventRequestTrackPage'
import { ConcernDetailPage } from '../pages/personnel/concerns/ConcernDetailPage'
import { ConcernListPage } from '../pages/personnel/concerns/ConcernListPage'
import { DashboardPage } from '../pages/personnel/DashboardPage'
import { DesignSystemPage } from '../pages/public/DesignSystemPage'
import { LandingPage } from '../pages/public/LandingPage'
import { NotFoundPage } from '../pages/public/NotFoundPage'
import { STAFF_ROLES } from '../types/auth'
import { ProtectedRoute } from './ProtectedRoute'

const publicRoutes: RouteObject[] = [
  { index: true, element: <LandingPage /> },
  { path: 'concerns/submit', element: <ConcernSubmitPage /> },
  { path: 'concerns/track', element: <ConcernTrackPage /> },
  { path: 'event-requests/submit', element: <EventRequestSubmitPage /> },
  { path: 'event-requests/track', element: <EventRequestTrackPage /> },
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

/* Event request review is for Administrators and Authorized Personnel only; loaded on demand. */
const EventRequestListPage = lazy(() => import('../pages/personnel/event-requests/EventRequestListPage').then((m) => ({ default: m.EventRequestListPage })))
const EventRequestDetailPage = lazy(() => import('../pages/personnel/event-requests/EventRequestDetailPage').then((m) => ({ default: m.EventRequestDetailPage })))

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

/**
 * Event request review: Administrators and Authorized Personnel (E6). Assigned Personnel see the
 * access-restricted panel. The API enforces the same rule.
 */
const reviewerOnly = (element: ReactNode) => (
  <ProtectedRoute roles={['administrator', 'authorized_personnel']}>
    <Suspense fallback={<PageLoading />}>{element}</Suspense>
  </ProtectedRoute>
)

const staffRoutes: RouteObject[] = [
  { index: true, element: <DashboardPage /> },
  { path: 'concerns', element: <ConcernListPage /> },
  { path: 'concerns/:concernId', element: <ConcernDetailPage /> },
  { path: 'event-requests', element: reviewerOnly(<EventRequestListPage />) },
  { path: 'event-requests/:eventRequestId', element: reviewerOnly(<EventRequestDetailPage />) },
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
