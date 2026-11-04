import type { ConcernStatus } from './staff'

/** Response of POST /api/public/concerns — only what the resident needs to track it. */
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

/** Response of POST /api/public/concerns/track — the resident-facing view (no personal data). */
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

/** One row of GET /api/staff/concerns. */
export interface StaffConcernListItem {
  concern_id: number
  reference_no: string
  status: ConcernStatus
  barangay: string | null
  location: string
  description_excerpt: string
  category: string | null
  office: string | null
  has_attachment: boolean
  submitted_at: string
}

/** GET /api/staff/concerns/{id}. */
export interface StaffConcernDetail {
  concern_id: number
  reference_no: string
  status: ConcernStatus
  barangay: { barangay_id: number; barangay_name: string | null }
  location: string
  description: string
  submitter: { name: string; contact_number: string; contact_email: string | null }
  category: string | null
  office: string | null
  classified_at: string | null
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

export interface StaffConcernFilters {
  status?: ConcernStatus | ''
  barangay_id?: string
  search?: string
  from?: string
  to?: string
  page?: number
}
