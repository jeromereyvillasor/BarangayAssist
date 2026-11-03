import axios, { AxiosError } from 'axios'
import type { ApiFailure, ApiSuccess } from '../../types/api'

/**
 * Shared Axios instance. Requests go to /api on the same origin (proxied to
 * the Laravel API in development) with cookies included. Axios sends Laravel's
 * XSRF-TOKEN cookie back as the X-XSRF-TOKEN header for Sanctum CSRF protection.
 */
export const api = axios.create({
  baseURL: '/api',
  withCredentials: true,
  withXSRFToken: true,
  headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
  timeout: 30000,
})

/** Error with a user-presentable message and optional field errors from the API. */
export class ApiError extends Error {
  readonly status: number
  readonly fieldErrors: Record<string, string[]>

  constructor(message: string, status: number, fieldErrors: Record<string, string[]> = {}) {
    super(message)
    this.name = 'ApiError'
    this.status = status
    this.fieldErrors = fieldErrors
  }
}

export function toApiError(error: unknown): ApiError {
  if (error instanceof ApiError) return error
  if (error instanceof AxiosError) {
    const body = error.response?.data as Partial<ApiFailure> | undefined
    if (body && body.success === false && typeof body.message === 'string') {
      return new ApiError(body.message, error.response?.status ?? 0, body.errors ?? {})
    }
    if (!error.response) {
      return new ApiError('The server could not be reached. Check your connection and try again.', 0)
    }
  }
  return new ApiError('Something went wrong. Please try again.', 0)
}

/** GET helper that unwraps the { success, data } envelope. */
export async function apiGet<T>(url: string, params?: Record<string, unknown>): Promise<T> {
  try {
    const response = await api.get<ApiSuccess<T>>(url, { params })
    return response.data.data
  } catch (error) {
    throw toApiError(error)
  }
}
