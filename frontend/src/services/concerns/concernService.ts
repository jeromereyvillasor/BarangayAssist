import type { Paginated } from '../../types/api'
import type {
  ConcernReceipt,
  ConcernStatusUpdate,
  ConcernSubmission,
  PublicConcern,
  ReviewDecision,
  RoutingOptions,
  StaffConcernDetail,
  StaffConcernFilters,
  StaffConcernListItem,
} from '../../types/concern'
import { apiGet, apiGetPaginated, apiPost, ensureCsrfCookie, toApiError } from '../api/client'

async function withCsrf<T>(request: () => Promise<T>): Promise<T> {
  try {
    await ensureCsrfCookie()
  } catch (error) {
    throw toApiError(error)
  }
  return request()
}

export const concernService = {
  /** Public submission (multipart, because of the optional photo). */
  submit(input: ConcernSubmission): Promise<ConcernReceipt> {
    const form = new FormData()
    form.append('barangay_id', String(input.barangay_id))
    form.append('submitter_name', input.submitter_name)
    form.append('contact_number', input.contact_number)
    form.append('contact_email', input.contact_email)
    form.append('location', input.location)
    form.append('description', input.description)
    if (input.photo) form.append('photo', input.photo)

    return withCsrf(() => apiPost<ConcernReceipt>('/public/concerns', form))
  },

  /** Public tracking by reference number + the mobile number used at submission. */
  track(referenceNo: string, contactNumber: string): Promise<PublicConcern> {
    return withCsrf(() => apiPost<PublicConcern>('/public/concerns/track', { reference_no: referenceNo, contact_number: contactNumber }))
  },

  list(filters: StaffConcernFilters): Promise<Paginated<StaffConcernListItem>> {
    const params = Object.fromEntries(Object.entries(filters).filter(([, value]) => value !== '' && value !== undefined))
    return apiGetPaginated<StaffConcernListItem>('/staff/concerns', params)
  },

  show: (concernId: number) => apiGet<StaffConcernDetail>(`/staff/concerns/${concernId}`),

  routingOptions: (concernId: number, categoryId: number) =>
    apiGet<RoutingOptions>(`/staff/concerns/${concernId}/routing-options`, { category_id: categoryId }),

  /** Saves the reviewer's decision; with office and personnel it also makes the initial assignment. */
  review: (concernId: number, decision: ReviewDecision) => apiPost<StaffConcernDetail>(`/staff/concerns/${concernId}/review`, decision),

  /** Moves the concern to In Progress or Resolved (current assignee only). */
  updateStatus: (concernId: number, update: ConcernStatusUpdate) => apiPost<StaffConcernDetail>(`/staff/concerns/${concernId}/status`, update),

  /** Queues another AI analysis (only offered when the service is configured). */
  requestAnalysis: (concernId: number) => apiPost<{ queued: boolean }>(`/staff/concerns/${concernId}/ai-analysis`),
}
