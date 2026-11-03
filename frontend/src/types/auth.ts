export type RoleKey = 'administrator' | 'authorized_personnel' | 'assigned_personnel' | 'resident'

/** Roles that may use the staff workspace (mirrors AuthService::STAFF_ROLES in Laravel). */
export const STAFF_ROLES: RoleKey[] = ['administrator', 'authorized_personnel', 'assigned_personnel']

export interface AuthUser {
  user_id: number
  full_name: string
  email: string
  account_status: 'active' | 'inactive' | 'locked'
  last_login_at: string | null
  role: {
    role_key: RoleKey
    role_name: string
  }
}
