import type { FormEvent, ReactNode } from 'react'
import { Button } from '../common/Button'
import { Alert } from '../feedback/Alert'
import { Modal } from '../feedback/Modal'

interface FormModalProps {
  open: boolean
  title: string
  submitLabel: string
  submitting: boolean
  error: string | null
  onSubmit: (event: FormEvent) => void
  onClose: () => void
  children: ReactNode
}

/** A dialog containing one configuration form, with a form-level error area. */
export function FormModal({ open, title, submitLabel, submitting, error, onSubmit, onClose, children }: FormModalProps) {
  return (
    <Modal open={open} title={title} onClose={onClose}>
      <form onSubmit={onSubmit} noValidate className="space-y-4">
        {error && (
          <Alert tone="danger" title="Not saved">
            {error}
          </Alert>
        )}
        {children}
        <div className="-mx-5 -mb-4 flex justify-end gap-2 border-t border-line bg-canvas px-5 py-3">
          <Button variant="secondary" onClick={onClose} disabled={submitting}>
            Cancel
          </Button>
          <Button type="submit" loading={submitting}>
            {submitLabel}
          </Button>
        </div>
      </form>
    </Modal>
  )
}
