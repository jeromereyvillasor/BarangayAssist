import type { RoleKey } from './auth'

export type RecordStatus = 'active' | 'inactive'
export type AccountStatus = 'active' | 'inactive' | 'locked'

/** GET /api/v1/admin/lookups — options for configuration forms. */
export interface AdminLookups {
  roles: Array<{ role_key: RoleKey; role_name: string; assignable: boolean }>
  barangays: Array<{ barangay_id: number; barangay_name: string; status: RecordStatus }>
  categories: Array<{ category_id: number; category_name: string; status: RecordStatus }>
  offices: Array<{ office_id: number; office_name: string; barangay_id: number | null; barangay_name: string | null; status: RecordStatus }>
  staff_accounts: Array<{ user_id: number; full_name: string; email: string; role_key: RoleKey; account_status: AccountStatus }>
  personnel: Array<{ personnel_id: number; office_id: number; full_name: string | null; position: string; status: RecordStatus }>
}

export interface OfficeRecord {
  office_id: number
  office_name: string
  description: string | null
  level: 'municipal' | 'barangay'
  barangay: { barangay_id: number; barangay_name: string | null } | null
  status: RecordStatus
  active_personnel_count: number
  active_routing_count: number
}

export interface StaffAccount {
  user_id: number
  full_name: string
  email: string
  role: { role_key: RoleKey; role_name: string }
  account_status: AccountStatus
  /** False for administrator and resident accounts, which cannot be changed on the web. */
  editable: boolean
  is_current_user: boolean
  offices: Array<{ personnel_id: number; office_name: string | null; position: string; status: RecordStatus }>
  last_login_at: string | null
}

export interface PersonnelRecord {
  personnel_id: number
  position: string
  status: RecordStatus
  account: { user_id: number; full_name: string | null; email: string | null; role_key: RoleKey | null; account_status: AccountStatus | null }
  office: { office_id: number; office_name: string | null; barangay_name: string | null; status: RecordStatus | null }
}

export interface RoutingRule {
  routing_id: number
  category: { category_id: number; category_name: string | null; status: RecordStatus | null }
  office: { office_id: number; office_name: string | null; barangay_name: string | null; status: RecordStatus | null }
  barangay: { barangay_id: number; barangay_name: string | null } | null
  scope: 'all_barangays' | 'barangay'
  default_personnel: { personnel_id: number; full_name: string | null; position: string; usable: boolean } | null
  notes: string | null
  status: RecordStatus
  /** True only while the rule, its category, and its office are all active. */
  usable: boolean
}

export interface RoutingCoverage {
  category_id: number
  category_name: string
  category_status: RecordStatus
  all_barangay_rules: number
  barangay_specific_rules: number
  covered: boolean
}

export interface RoutingPreviewItem {
  routing_id: number
  office: { office_id: number; office_name: string | null; barangay_name: string | null }
  scope: 'all_barangays' | 'barangay'
  default_personnel: { personnel_id: number; full_name: string; position: string } | null
}

export interface CategoryRecord {
  category_id: number
  category_name: string
  description: string | null
  status: RecordStatus
  active_routing_count: number
  concern_count: number
}

export interface BarangayRecord {
  barangay_id: number
  barangay_name: string
  status: RecordStatus
  office_count: number
  concern_count: number
}
