import type { ConcernStatus } from './staff'

/** Response of POST /api/v1/public/concerns — only what the resident needs to track it. */
export interface ConcernReceipt {
  reference_no: string
  status: ConcernStatus
  submitted_at: string
}

export interface ConcernSubmission {
  barangay_id: number
  submitter_name: string
  contact_number: string
  contact_email: string
  location: string
  description: string
  photo: File | null
}

/** Response of POST /api/v1/public/concerns/track — the resident-facing view (no personal data). */
export interface PublicConcern {
  reference_no: string
  status: ConcernStatus
  barangay: string | null
  location: string
  description: string
  category: string | null
  assigned_office: string | null
  submitted_at: string
  last_updated_at: string
  timeline: Array<{
    status: ConcernStatus
    remarks: string | null
    is_resolution: boolean
    updated_at: string
  }>
}

/** One row of GET /api/v1/staff/concerns. */
export interface StaffConcernListItem {
  concern_id: number
  reference_no: string
  status: ConcernStatus
  barangay: string | null
  location: string
  description_excerpt: string
  /** Final, human-confirmed values. */
  category: string | null
  office: string | null
  confirmed: boolean
  /** The latest advisory AI suggestion: none = not analysed yet. */
  ai_status: 'none' | 'suggested' | 'no_suggestion'
  ai_category: string | null
  has_attachment: boolean
  submitted_at: string
}

/** The original, advisory AI suggestion. It never carries a numeric confidence. */
export interface AiRecommendation {
  ai_id: number
  result_status: 'completed' | 'failed' | 'invalid'
  has_suggestion: boolean
  uncertain: boolean
  /** Reviewers only; null for Assigned Personnel and for completed analyses. */
  unavailable_reason: 'not_configured' | 'service_unavailable' | 'invalid_response' | null
  category: { category_id: number; category_name: string | null; status: string | null } | null
  office: { office_id: number; office_name: string | null; status: string | null } | null
  personnel: { personnel_id: number; full_name: string | null; position: string } | null
  route_summary: string | null
  reason: string | null
  /** Reviewers only. */
  source: string | null
  created_at: string
  reviewed_at: string | null
  reviewed_by: string | null
  review_outcome: 'confirmed' | 'modified' | null
}

/** GET /api/v1/staff/concerns/{id}. */
export interface StaffConcernDetail {
  concern_id: number
  reference_no: string
  status: ConcernStatus
  barangay: { barangay_id: number; barangay_name: string | null }
  location: string
  description: string
  submitter: { name: string; contact_number: string; contact_email: string | null }
  /** Final, human-confirmed decision. */
  category: string | null
  category_id: number | null
  office: string | null
  classified_at: string | null
  classified_by: string | null
  classification_remarks: string | null
  /**
   * Automatic routing (staff only): null until a person confirms the category; then the
   * routed office, or the recorded problem. not_routed: confirmed before automatic routing.
   */
  routing: { status: 'routed' | 'missing' | 'ambiguous' | 'not_routed'; office: string | null; problem: string | null; message: string | null } | null
  ai_recommendation: AiRecommendation | null
  assignment: {
    office: string | null
    personnel: string | null
    position: string | null
    confirmed_by: string | null
    assigned_at: string
  } | null
  /** can_start_work and can_resolve are true only for the current assignee, at the matching status. */
  permissions: { can_review: boolean; can_request_analysis: boolean; can_start_work: boolean; can_resolve: boolean }
  submitted_at: string
  updated_at: string
  attachments: Array<{
    attachment_id: number
    original_name: string
    mime_type: string
    file_size: number
    uploaded_at: string
    url: string
  }>
  history: Array<{
    history_id: number
    previous_status: ConcernStatus | null
    new_status: ConcernStatus
    remarks: string | null
    is_public: boolean
    is_resolution: boolean
    updated_by: string | null
    updated_at: string
  }>
}

/**
 * GET /api/v1/staff/concerns/{id}/routing-options: where a concern of this category is routed
 * (the same municipal resolver as the review), and who can be assigned there. destinations has
 * the routed office only, or nothing when routing is missing or ambiguous.
 */
export interface RoutingOptions {
  category_id: number
  routing: {
    status: 'routed' | 'missing' | 'ambiguous'
    problem: string | null
    message: string | null
    office: { office_id: number; office_name: string | null } | null
    candidates: Array<{ office_id: number; office_name: string | null }>
  }
  destinations: Array<{
    routing_id: number
    scope: 'all_barangays'
    office: { office_id: number; office_name: string | null; barangay_name: string | null }
    default_personnel_id: number | null
    personnel: Array<{ personnel_id: number; full_name: string; position: string }>
  }>
}

/** POST /api/v1/staff/concerns/{id}/review — category only, or with office and personnel for the initial assignment. */
export interface ReviewDecision {
  ai_id: number | null
  category_id: number
  office_id: number | null
  personnel_id: number | null
  remarks: string | null
}

/**
 * POST /api/v1/staff/concerns/{id}/status — by the current assignee only.
 * remarks: the resolution remark, required to resolve and shown to the resident;
 * internal_note: optional, staff only.
 */
export interface ConcernStatusUpdate {
  status: 'in_progress' | 'resolved'
  expected_status: ConcernStatus
  remarks: string | null
  internal_note: string | null
}

export interface StaffConcernFilters {
  status?: ConcernStatus | ''
  awaiting_review?: string
  barangay_id?: string
  search?: string
  /** Submission date range (inclusive), YYYY-MM-DD. */
  date_from?: string
  date_to?: string
  page?: number
}
