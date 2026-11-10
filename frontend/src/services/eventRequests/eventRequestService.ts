import type { Paginated } from '../../types/api'
import type {
  EventRequestAction,
  EventRequestDetailsInput,
  EventRequestReceipt,
  EventRequestResubmission,
  EventRequestSubmission,
  PublicEventRequest,
  StaffEventRequestDetail,
  StaffEventRequestFilters,
  StaffEventRequestListItem,
} from '../../types/eventRequest'
import { apiGet, apiGetPaginated, apiPost, ensureCsrfCookie, toApiError } from '../api/client'

async function withCsrf<T>(request: () => Promise<T>): Promise<T> {
  try {
    await ensureCsrfCookie()
  } catch (error) {
    throw toApiError(error)
  }
  return request()
}

const DETAIL_FIELDS: Array<keyof EventRequestDetailsInput> = [
  'event_title',
  'event_type',
  'event_type_other',
  'purpose',
  'proposed_date',
  'proposed_start_time',
  'proposed_end_time',
  'proposed_venue',
  'expected_attendees',
  'contact_email',
]

/** Multipart body; empty strings reach Laravel as null. Documents are sent as documents[]. */
function toFormData(fields: Record<string, string | number>, documents: File[]): FormData {
  const form = new FormData()
  for (const [key, value] of Object.entries(fields)) form.append(key, String(value))
  for (const document of documents) form.append('documents[]', document)
  return form
}

function details(input: EventRequestDetailsInput): Record<string, string> {
  return Object.fromEntries(DETAIL_FIELDS.map((field) => [field, input[field]]))
}

export const eventRequestService = {
  /** The interim event types (pending LGU confirmation). */
  eventTypes: () => apiGet<string[]>('/public/event-types'),

  submit(input: EventRequestSubmission): Promise<EventRequestReceipt> {
    const form = toFormData(
      { barangay_id: input.barangay_id, organizer_name: input.organizer_name, contact_number: input.contact_number, ...details(input) },
      input.documents,
    )
    return withCsrf(() => apiPost<EventRequestReceipt>('/public/event-requests', form))
  },

  /** Public tracking by reference number + the mobile number used at submission. */
  track(referenceNo: string, contactNumber: string): Promise<PublicEventRequest> {
    return withCsrf(() => apiPost<PublicEventRequest>('/public/event-requests/track', { reference_no: referenceNo, contact_number: contactNumber }))
  },

  /** The requester's update while the request is For Revision. */
  resubmit(input: EventRequestResubmission): Promise<PublicEventRequest> {
    const form = toFormData(
      { reference_no: input.reference_no, contact_number: input.contact_number, response_note: input.response_note, ...details(input) },
      input.documents,
    )
    return withCsrf(() => apiPost<PublicEventRequest>('/public/event-requests/resubmit', form))
  },

  list(filters: StaffEventRequestFilters): Promise<Paginated<StaffEventRequestListItem>> {
    const params = Object.fromEntries(Object.entries(filters).filter(([, value]) => value !== '' && value !== undefined))
    return apiGetPaginated<StaffEventRequestListItem>('/staff/event-requests', params)
  },

  show: (eventRequestId: number) => apiGet<StaffEventRequestDetail>(`/staff/event-requests/${eventRequestId}`),

  /** expectedHistoryId is the newest history entry the reviewer saw; a newer one makes the server refuse with 409. */
  decide: (eventRequestId: number, action: EventRequestAction, remarks: string, expectedHistoryId: number) =>
    apiPost<StaffEventRequestDetail>(`/staff/event-requests/${eventRequestId}/decision`, {
      action,
      remarks: remarks.trim() || null,
      expected_history_id: expectedHistoryId,
    }),

  addNote: (eventRequestId: number, note: string) => apiPost<StaffEventRequestDetail>(`/staff/event-requests/${eventRequestId}/notes`, { note }),
}
