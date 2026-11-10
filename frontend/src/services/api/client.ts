import axios, { AxiosError, type InternalAxiosRequestConfig } from 'axios'
import type { ApiFailure, ApiSuccess, Paginated, PaginationMeta } from '../../types/api'

/**
 * Shared Axios instance. Requests go to the versioned API, /api/v1, on the same
 * origin (proxied to the Laravel API in development) with cookies included.
 * Axios sends Laravel's XSRF-TOKEN cookie back as the X-XSRF-TOKEN header for
 * Sanctum CSRF protection. The CSRF cookie route itself is not versioned.
 */
export const api = axios.create({
  baseURL: '/api/v1',
  withCredentials: true,
  withXSRFToken: true,
  headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
  timeout: 30000,
})

/** Asks Laravel to set the XSRF-TOKEN cookie. Required before the first state-changing request. */
export async function ensureCsrfCookie(): Promise<void> {
  await api.get('/sanctum/csrf-cookie', { baseURL: '' })
}

let unauthorizedHandler: (() => void) | null = null

/** Lets the auth store react when the server reports that the session has ended. */
export function setUnauthorizedHandler(handler: () => void): void {
  unauthorizedHandler = handler
}

api.interceptors.response.use(undefined, async (error: unknown) => {
  if (!(error instanceof AxiosError) || !error.config) throw error
  const config = error.config as InternalAxiosRequestConfig & { _csrfRetried?: boolean }
  const status = error.response?.status

  // 419: the CSRF token is missing or expired. Refresh it and retry once.
  if (status === 419 && !config._csrfRetried) {
    config._csrfRetried = true
    await ensureCsrfCookie()
    return api.request(config)
  }

  // 401 on anything other than the session check or sign-in means the session ended.
  if (status === 401 && !config.url?.startsWith('/auth/')) {
    unauthorizedHandler?.()
  }

  throw error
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

/** GET helper for paginated lists; keeps the pagination meta. */
export async function apiGetPaginated<T>(url: string, params?: Record<string, unknown>): Promise<Paginated<T>> {
  try {
    const response = await api.get<ApiSuccess<T[]> & { meta: PaginationMeta }>(url, { params })
    return { data: response.data.data, meta: response.data.meta }
  } catch (error) {
    throw toApiError(error)
  }
}

/** PATCH helper that unwraps the { success, data } envelope. */
export async function apiPatch<T>(url: string, body?: unknown): Promise<T> {
  try {
    const response = await api.patch<ApiSuccess<T>>(url, body)
    return response.data.data
  } catch (error) {
    throw toApiError(error)
  }
}

/**
 * POST helper that unwraps the { success, data } envelope. A FormData body is
 * sent as multipart/form-data (used for photo uploads).
 */
export async function apiPost<T>(url: string, body?: unknown): Promise<T> {
  try {
    const response = await api.post<ApiSuccess<T>>(url, body)
    return response.data.data
  } catch (error) {
    throw toApiError(error)
  }
}
