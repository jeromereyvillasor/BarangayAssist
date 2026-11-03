import { createBrowserRouter, RouterProvider, type RouteObject } from 'react-router-dom'
import { PublicLayout } from '../layouts/PublicLayout'
import { StaffLayout } from '../layouts/StaffLayout'
import { LoginPage } from '../pages/auth/LoginPage'
import { DashboardPage } from '../pages/personnel/DashboardPage'
import { DesignSystemPage } from '../pages/public/DesignSystemPage'
import { LandingPage } from '../pages/public/LandingPage'
import { ModulePendingPage } from '../pages/public/ModulePendingPage'
import { NotFoundPage } from '../pages/public/NotFoundPage'
import { STAFF_ROLES } from '../types/auth'
import { ProtectedRoute } from './ProtectedRoute'

const publicRoutes: RouteObject[] = [
  { index: true, element: <LandingPage /> },
  {
    path: 'concerns/submit',
    element: <ModulePendingPage title="Submit a Citizen Concern" description="Report a community concern to your barangay or the municipal LGU." phase="Phase 4 (Concern Management)" />,
  },
  {
    path: 'concerns/track',
    element: <ModulePendingPage title="Track a Citizen Concern" description="Check the status of a concern using its reference number." phase="Phase 4 (Concern Management)" />,
  },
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

const staffRoutes: RouteObject[] = [{ index: true, element: <DashboardPage /> }]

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
