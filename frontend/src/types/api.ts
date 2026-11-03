/** Envelope returned by every PHP API endpoint. */
export interface ApiSuccess<T> {
  success: true
  data: T
  meta?: PaginationMeta
}

export interface ApiFailure {
  success: false
  message: string
  errors?: Record<string, string[]>
}

export type ApiResponse<T> = ApiSuccess<T> | ApiFailure

export interface PaginationMeta {
  page: number
  per_page: number
  total: number
  total_pages: number
}

export interface HealthStatus {
  api: 'ok'
  database: 'connected' | 'unavailable'
  time: string
}
