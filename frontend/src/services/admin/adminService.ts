import type { Paginated } from '../../types/api'
import type {
  AdminLookups,
  BarangayRecord,
  CategoryRecord,
  OfficeRecord,
  PersonnelRecord,
  RoutingCoverage,
  RoutingPreviewItem,
  RoutingRule,
  StaffAccount,
} from '../../types/admin'
import { apiGet, apiGetPaginated, apiPatch, apiPost } from '../api/client'

type Params = Record<string, string | number | undefined>

/** Drops empty filter values so they are not sent as query parameters. */
function clean(params: Params): Record<string, string | number> {
  return Object.fromEntries(Object.entries(params).filter(([, v]) => v !== '' && v !== undefined)) as Record<string, string | number>
}

/** Administrative configuration API (LGU Administrators only; enforced by the server). */
export const adminService = {
  lookups: () => apiGet<AdminLookups>('/admin/lookups'),

  offices: (params: Params) => apiGetPaginated<OfficeRecord>('/admin/offices', clean(params)),
  createOffice: (body: Partial<OfficeRecord> & { barangay_id?: number | null }) => apiPost<OfficeRecord>('/admin/offices', body),
  updateOffice: (id: number, body: Record<string, unknown>) => apiPatch<OfficeRecord>(`/admin/offices/${id}`, body),

  accounts: (params: Params) => apiGetPaginated<StaffAccount>('/admin/users', clean(params)),
  createAccount: (body: Record<string, unknown>) => apiPost<StaffAccount>('/admin/users', body),
  updateAccount: (id: number, body: Record<string, unknown>) => apiPatch<StaffAccount>(`/admin/users/${id}`, body),
  resetPassword: (id: number, password: string, confirmation: string) =>
    apiPost<{ password_reset: true }>(`/admin/users/${id}/password`, { password, password_confirmation: confirmation }),

  personnel: (params: Params) => apiGetPaginated<PersonnelRecord>('/admin/personnel', clean(params)),
  createPersonnel: (body: Record<string, unknown>) => apiPost<PersonnelRecord>('/admin/personnel', body),
  updatePersonnel: (id: number, body: Record<string, unknown>) => apiPatch<PersonnelRecord>(`/admin/personnel/${id}`, body),

  routing: (params: Params): Promise<Paginated<RoutingRule>> => apiGetPaginated<RoutingRule>('/admin/routing-destinations', clean(params)),
  routingCoverage: () => apiGet<RoutingCoverage[]>('/admin/routing-destinations/coverage'),
  /** Routing is municipality-wide, so no barangay is sent (the API still accepts and ignores one). */
  routingPreview: (categoryId: number) => apiGet<RoutingPreviewItem[]>('/admin/routing-destinations/preview', { category_id: categoryId }),
  createRouting: (body: Record<string, unknown>) => apiPost<RoutingRule>('/admin/routing-destinations', body),
  updateRouting: (id: number, body: Record<string, unknown>) => apiPatch<RoutingRule>(`/admin/routing-destinations/${id}`, body),

  categories: (params: Params) => apiGet<CategoryRecord[]>('/admin/categories', clean(params)),
  createCategory: (body: Record<string, unknown>) => apiPost<CategoryRecord>('/admin/categories', body),
  updateCategory: (id: number, body: Record<string, unknown>) => apiPatch<CategoryRecord>(`/admin/categories/${id}`, body),

  barangays: (params: Params) => apiGet<BarangayRecord[]>('/admin/barangays', clean(params)),
  createBarangay: (body: Record<string, unknown>) => apiPost<BarangayRecord>('/admin/barangays', body),
  updateBarangay: (id: number, body: Record<string, unknown>) => apiPatch<BarangayRecord>(`/admin/barangays/${id}`, body),
}
