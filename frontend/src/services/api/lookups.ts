import type { Barangay, ConcernCategory } from '../../types/lookups'
import { apiGet } from './client'

export const lookupService = {
  barangays: () => apiGet<Barangay[]>('/public/barangays'),
  categories: () => apiGet<ConcernCategory[]>('/public/categories'),
}
