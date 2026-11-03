import type { BadgeTone } from '../components/common/Badge'
import type { RoleKey } from '../types/auth'
import type { ConcernStatus, EventRequestStatus } from '../types/staff'

export const roleLabels: Record<RoleKey, string> = {
  administrator: 'LGU Administrator',
  authorized_personnel: 'Authorized Personnel',
  assigned_personnel: 'Assigned Personnel',
  resident: 'Resident',
}

export const concernStatusLabels: Record<ConcernStatus, string> = {
  submitted: 'Submitted',
  for_review: 'For Review',
  assigned: 'Assigned',
  in_progress: 'In Progress',
  resolved: 'Resolved',
}

export const eventRequestStatusLabels: Record<EventRequestStatus, string> = {
  submitted: 'Submitted',
  for_review: 'For Review',
  for_revision: 'For Revision',
  approved: 'Approved',
  rejected: 'Rejected',
}

/** Functional status tones shared by badges across the staff workspace. */
export const concernStatusTones: Record<ConcernStatus, BadgeTone> = {
  submitted: 'neutral',
  for_review: 'warning',
  assigned: 'brand',
  in_progress: 'brand',
  resolved: 'success',
}

export const eventRequestStatusTones: Record<EventRequestStatus, BadgeTone> = {
  submitted: 'neutral',
  for_review: 'warning',
  for_revision: 'warning',
  approved: 'success',
  rejected: 'danger',
}
