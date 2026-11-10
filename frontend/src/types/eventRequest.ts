import type { EventRequestStatus } from './staff'

/** History decisions recorded for an event request (event_request_history.decision). */
export type EventRequestDecision =
  | 'submitted'
  | 'under_review'
  | 'approved'
  | 'rejected'
  | 'request_information'
  | 'request_revision'
  | 'resubmitted'
  | 'internal_note'

/** Reviewer actions accepted by POST /api/v1/staff/event-requests/{id}/decision. */
export type EventRequestAction = 'start_review' | 'request_information' | 'request_revision' | 'approve' | 'reject'

/** Event details shared by the submission and update forms. */
export interface EventRequestDetailsInput {
  event_title: string
  event_type: string
  event_type_other: string
  purpose: string
  proposed_date: string
  proposed_start_time: string
  proposed_end_time: string
  proposed_venue: string
  expected_attendees: string
  contact_email: string
}

/** POST /api/v1/public/event-requests (multipart). */
export interface EventRequestSubmission extends EventRequestDetailsInput {
  barangay_id: number
  organizer_name: string
  contact_number: string
  documents: File[]
}

/** POST /api/v1/public/event-requests/resubmit (multipart). A blank contact email keeps the stored one. */
export interface EventRequestResubmission extends EventRequestDetailsInput {
  reference_no: string
  contact_number: string
  response_note: string
  documents: File[]
}

/** Response of POST /api/v1/public/event-requests: only what the requester needs to track it. */
export interface EventRequestReceipt {
  reference_no: string
  status: EventRequestStatus
  submitted_at: string
}

/** The requester's view (POST /api/v1/public/event-requests/track): no contact details, reviewer names, or internal notes. */
export interface PublicEventRequest {
  reference_no: string
  status: EventRequestStatus
  event_title: string
  event_type: string
  event_type_option: string
  event_type_other: string | null
  barangay: string | null
  purpose: string
  proposed_date: string
  proposed_start_time: string
  proposed_end_time: string | null
  proposed_venue: string
  expected_attendees: number
  submitted_at: string
  last_updated_at: string
  documents: Array<{ name: string; uploaded_at: string }>
  can_resubmit: boolean
  revision_request: { type: EventRequestDecision; remarks: string | null; requested_at: string } | null
  timeline: Array<{ decision: EventRequestDecision; status: EventRequestStatus; remarks: string | null; updated_at: string }>
}

/** One row of GET /api/v1/staff/event-requests. */
export interface StaffEventRequestListItem {
  event_request_id: number
  reference_no: string
  event_title: string
  event_type: string
  organizer_name: string
  barangay: string | null
  proposed_date: string
  proposed_start_time: string
  status: EventRequestStatus
  last_decision: { decision: EventRequestDecision; updated_at: string } | null
  document_count: number
  submitted_at: string
}

/** GET /api/v1/staff/event-requests/{id}, for Administrators and Authorized Personnel. */
export interface StaffEventRequestDetail {
  event_request_id: number
  reference_no: string
  status: EventRequestStatus
  event_title: string
  event_type: string
  purpose: string
  barangay: { barangay_id: number; barangay_name: string | null }
  proposed_date: string
  proposed_start_time: string
  proposed_end_time: string | null
  proposed_venue: string
  expected_attendees: number
  organizer: { name: string; contact_number: string; contact_email: string | null }
  submitted_at: string
  updated_at: string
  attachments: Array<{ attachment_id: number; original_name: string; mime_type: string; file_size: number; uploaded_at: string; url: string }>
  history: Array<{
    history_id: number
    decision: EventRequestDecision
    previous_status: EventRequestStatus | null
    new_status: EventRequestStatus
    remarks: string | null
    is_public: boolean
    recorded_by: string
    updated_at: string
  }>
  latest_history_id: number
  allowed_actions: EventRequestAction[]
  can_add_note: boolean
  same_date: Array<{
    event_request_id: number
    reference_no: string
    event_title: string
    proposed_venue: string
    proposed_start_time: string
    barangay: string | null
    status: EventRequestStatus
  }>
}

export interface StaffEventRequestFilters {
  status?: EventRequestStatus | ''
  awaiting_decision?: string
  barangay_id?: string
  search?: string
  date_from?: string
  date_to?: string
  page?: number
}
