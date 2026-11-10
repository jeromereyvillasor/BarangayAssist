export type ConcernStatus = 'submitted' | 'for_review' | 'assigned' | 'in_progress' | 'resolved'
export type EventRequestStatus = 'submitted' | 'for_review' | 'for_revision' | 'approved' | 'rejected'

export interface StatusCounts<S extends string> {
  total: number
  by_status: Record<S, number>
}

/** GET /api/v1/staff/overview — counts scoped to the signed-in user's role. */
export interface StaffOverview {
  scope: 'all' | 'assigned'
  concerns: StatusCounts<ConcernStatus>
  event_requests: StatusCounts<EventRequestStatus> | null
  configuration: {
    barangays: number
    categories: number
    offices: number
    personnel: number
    routing_destinations: number
    staff_accounts: number
  } | null
  /** Administrators only: whether an AI provider is configured. */
  ai_service_configured: boolean | null
}
