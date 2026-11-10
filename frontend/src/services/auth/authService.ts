import type { AuthUser } from '../../types/auth'
import { apiGet, apiPost, ensureCsrfCookie, toApiError } from '../api/client'

export const authService = {
  /** Signs in with the Sanctum session cookie. Fetches the CSRF cookie first. */
  async login(email: string, password: string): Promise<AuthUser> {
    try {
      await ensureCsrfCookie()
    } catch (error) {
      throw toApiError(error)
    }
    return apiPost<AuthUser>('/auth/login', { email, password })
  },

  logout: () => apiPost<{ signed_out: true }>('/auth/logout'),

  /** Returns the signed-in user, or throws ApiError with status 401 when signed out. */
  me: () => apiGet<AuthUser>('/auth/me'),
}
