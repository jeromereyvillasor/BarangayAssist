/** Envelope returned by every API endpoint. */
export interface ApiSuccess<T> {
  success: true
  data: T
  meta?: PaginationMeta
}

/** A paginated list as returned by Laravel's paginator through API resources. */
export interface Paginated<T> {
  data: T[]
  meta: PaginationMeta
}

export interface ApiFailure {
  success: false
  message: string
  errors?: Record<string, string[]>
}

export type ApiResponse<T> = ApiSuccess<T> | ApiFailure

export interface PaginationMeta {
  current_page: number
  last_page: number
  per_page: number
  total: number
  from: number | null
  to: number | null
}

export interface HealthStatus {
  api: 'ok'
  database: 'connected' | 'unavailable'
  time: string
}
