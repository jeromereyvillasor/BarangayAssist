import { create } from 'zustand'
import { setUnauthorizedHandler, toApiError } from '../services/api/client'
import { authService } from '../services/auth/authService'
import type { AuthUser, RoleKey } from '../types/auth'

/**
 * unknown:       the session has not been checked yet
 * authenticated: GET /api/v1/auth/me returned a user
 * guest:         not signed in
 * error:         the session could not be checked (e.g. server unreachable)
 */
export type AuthStatus = 'unknown' | 'authenticated' | 'guest' | 'error'

interface AuthState {
  user: AuthUser | null
  status: AuthStatus
  errorMessage: string | null
  /** Checks the current session once; later calls reuse the result. */
  initialize: () => Promise<void>
  /** Re-checks the session, e.g. after an error. */
  refresh: () => Promise<void>
  login: (email: string, password: string) => Promise<AuthUser>
  logout: () => Promise<void>
  hasRole: (...roles: RoleKey[]) => boolean
}

let pendingCheck: Promise<void> | null = null

export const useAuthStore = create<AuthState>((set, get) => ({
  user: null,
  status: 'unknown',
  errorMessage: null,

  initialize: () => {
    if (get().status !== 'unknown') return Promise.resolve()
    pendingCheck ??= get().refresh()
    return pendingCheck
  },

  refresh: async () => {
    try {
      const user = await authService.me()
      set({ user, status: 'authenticated', errorMessage: null })
    } catch (error) {
      const apiError = toApiError(error)
      if (apiError.status === 401 || apiError.status === 403) {
        set({ user: null, status: 'guest', errorMessage: null })
      } else {
        set({ user: null, status: 'error', errorMessage: apiError.message })
      }
    } finally {
      pendingCheck = null
    }
  },

  login: async (email, password) => {
    const user = await authService.login(email, password)
    set({ user, status: 'authenticated', errorMessage: null })
    return user
  },

  logout: async () => {
    try {
      await authService.logout()
    } finally {
      // Clear local state even if the server session had already expired.
      set({ user: null, status: 'guest', errorMessage: null })
    }
  },

  hasRole: (...roles) => {
    const key = get().user?.role.role_key
    return key !== undefined && roles.includes(key)
  },
}))

// When any request reports 401, the session has ended on the server.
setUnauthorizedHandler(() => useAuthStore.setState({ user: null, status: 'guest', errorMessage: null }))
