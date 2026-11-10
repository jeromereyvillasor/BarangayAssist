import type { StaffOverview } from '../../types/staff'
import { apiGet } from './client'

export interface StaffBarangayOption {
  barangay_id: number
  barangay_name: string
  status: 'active' | 'inactive'
}

export const staffService = {
  overview: () => apiGet<StaffOverview>('/staff/overview'),
  /** All barangays, including inactive ones, for filtering existing concerns. */
  barangays: () => apiGet<StaffBarangayOption[]>('/staff/barangays'),
}
