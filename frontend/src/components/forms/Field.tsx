import { useId, type ReactNode } from 'react'

interface FieldProps {
  label: string
  required?: boolean
  hint?: string
  error?: string
  /** Show "(optional)" after the label of non-required fields. Off for filter bars. */
  showOptional?: boolean
  /** Render prop receives the generated id and aria attributes for the control. */
  children: (control: { id: string; 'aria-invalid': boolean; 'aria-describedby'?: string }) => ReactNode
}

/** Label, control, hint, and error message with correct accessibility wiring. */
export function Field({ label, required, hint, error, showOptional = true, children }: FieldProps) {
  const id = useId()
  const hintId = hint ? `${id}-hint` : undefined
  const errorId = error ? `${id}-error` : undefined
  const describedBy = [hintId, errorId].filter(Boolean).join(' ') || undefined

  return (
    <div className="flex flex-col gap-1.5">
      <label htmlFor={id} className="text-label text-ink">
        {label}
        {required ? (
          <span className="ml-0.5 text-danger" aria-hidden="true">*</span>
        ) : (
          showOptional && <span className="ml-1.5 font-normal text-ink-muted">(optional)</span>
        )}
      </label>
      {children({ id, 'aria-invalid': Boolean(error), 'aria-describedby': describedBy })}
      {hint && !error && (
        <p id={hintId} className="text-[13px] text-ink-muted">
          {hint}
        </p>
      )}
      {error && (
        <p id={errorId} className="text-[13px] text-danger">
          {error}
        </p>
      )}
    </div>
  )
}
