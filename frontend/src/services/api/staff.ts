import type { StaffOverview } from '../../types/staff'
import { apiGet } from './client'

export const staffService = {
  overview: () => apiGet<StaffOverview>('/staff/overview'),
}
