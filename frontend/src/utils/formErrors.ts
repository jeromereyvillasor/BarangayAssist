import type { FieldValues, Path, UseFormSetError } from 'react-hook-form'
import { toApiError } from '../services/api/client'

/**
 * Applies a failed API call to a React Hook Form form: field errors from a 422
 * go onto the matching fields, anything else becomes a form-level message.
 * Returns the form-level message (or null when every error was placed on a field).
 */
export function applyServerErrors<T extends FieldValues>(error: unknown, fields: ReadonlyArray<Path<T>>, setError: UseFormSetError<T>): string | null {
  const apiError = toApiError(error)
  const unplaced: string[] = []

  for (const [field, messages] of Object.entries(apiError.fieldErrors)) {
    if ((fields as readonly string[]).includes(field)) setError(field as Path<T>, { message: messages[0] })
    else unplaced.push(messages[0])
  }

  if (apiError.status === 422 && unplaced.length === 0 && Object.keys(apiError.fieldErrors).length > 0) return null
  return unplaced[0] ?? apiError.message
}
