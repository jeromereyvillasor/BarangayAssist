import { useState, type FormEvent } from 'react'
import { Button } from '../common/Button'
import { Alert } from '../feedback/Alert'
import { ConfirmDialog } from '../feedback/ConfirmDialog'
import { Field } from '../forms/Field'
import { Textarea } from '../forms/controls'
import { toApiError } from '../../services/api/client'
import { concernService } from '../../services/concerns/concernService'
import { toast } from '../../store/toastStore'
import type { ConcernStatusUpdate, StaffConcernDetail } from '../../types/concern'

interface StatusUpdateFormProps {
  concern: StaffConcernDetail
  onSaved: (concern: StaffConcernDetail) => void
  onReload: () => void
}

type FieldName = 'remarks' | 'internal_note'

const REMARKS_MIN = 10
const TEXT_MAX = 1000

/**
 * Status updates by the current assignee (Phase 8): Start work (Assigned → In Progress)
 * or Mark as resolved (In Progress → Resolved). Shown only when the server allows the
 * action (permissions.can_start_work / can_resolve). The resolution remark is shown
 * to the resident; the internal note is for staff only. The server re-checks everything.
 */
export function StatusUpdateForm({ concern, onSaved, onReload }: StatusUpdateFormProps) {
  const resolving = concern.permissions.can_resolve
  const [remarks, setRemarks] = useState('')
  const [internalNote, setInternalNote] = useState('')
  const [errors, setErrors] = useState<Partial<Record<FieldName, string>>>({})
  const [formError, setFormError] = useState<{ message: string; conflict: boolean } | null>(null)
  const [confirming, setConfirming] = useState(false)
  const [saving, setSaving] = useState(false)

  const actionLabel = resolving ? 'Mark as resolved' : 'Start work'

  function validate(): boolean {
    const next: Partial<Record<FieldName, string>> = {}
    const trimmed = remarks.trim()
    if (resolving && trimmed === '') next.remarks = 'Describe how the concern was resolved. The resident will see this.'
    else if (resolving && trimmed.length < REMARKS_MIN) next.remarks = `Write at least ${REMARKS_MIN} characters about how the concern was resolved.`
    else if (trimmed.length > TEXT_MAX) next.remarks = 'Keep the resolution remarks under 1,000 characters.'
    if (internalNote.trim().length > TEXT_MAX) next.internal_note = 'Keep the internal note under 1,000 characters.'
    setErrors(next)
    return Object.keys(next).length === 0
  }

  function submit(e: FormEvent) {
    e.preventDefault()
    setFormError(null)
    if (validate()) setConfirming(true)
  }

  async function save() {
    const update: ConcernStatusUpdate = {
      status: resolving ? 'resolved' : 'in_progress',
      expected_status: concern.status,
      remarks: resolving ? remarks.trim() : null,
      internal_note: internalNote.trim() || null,
    }
    setSaving(true)
    try {
      const updated = await concernService.updateStatus(concern.concern_id, update)
      toast.success(resolving ? 'Concern marked as resolved.' : 'Concern marked as in progress.')
      setConfirming(false)
      setRemarks('')
      setInternalNote('')
      onSaved(updated)
    } catch (error) {
      const apiError = toApiError(error)
      setConfirming(false)
      const fieldErrors: Partial<Record<FieldName, string>> = {}
      for (const [field, messages] of Object.entries(apiError.fieldErrors)) {
        if (field === 'remarks' || field === 'internal_note') fieldErrors[field] = messages[0]
      }
      setErrors(fieldErrors)
      if (Object.keys(fieldErrors).length === 0) setFormError({ message: apiError.message, conflict: apiError.status === 409 })
    } finally {
      setSaving(false)
    }
  }

  return (
    <form onSubmit={submit} noValidate aria-label="Status update" className="space-y-5">
      {formError && (
        <Alert tone={formError.conflict ? 'warning' : 'danger'} title={formError.conflict ? 'This concern changed.' : 'The status was not updated.'}>
          <p>{formError.message}</p>
          {formError.conflict && (
            <Button variant="secondary" size="sm" className="mt-3" onClick={onReload}>
              Reload concern
            </Button>
          )}
        </Alert>
      )}

      <p className="text-sm text-ink-muted">
        {resolving
          ? 'When the work is finished, record how the concern was resolved. A resolved concern cannot be changed.'
          : 'Start work when your office begins handling this concern. The resident sees that work has started.'}
      </p>

      {resolving && (
        <Field
          label="Resolution remarks"
          required
          error={errors.remarks}
          hint="Shown to the resident on the tracking page. Do not include personal information."
        >
          {(p) => <Textarea {...p} rows={4} maxLength={TEXT_MAX} value={remarks} onChange={(e) => setRemarks(e.target.value)} />}
        </Field>
      )}

      <Field label="Internal note" error={errors.internal_note} hint="For staff only. Never shown to the resident.">
        {(p) => <Textarea {...p} rows={3} maxLength={TEXT_MAX} value={internalNote} onChange={(e) => setInternalNote(e.target.value)} />}
      </Field>

      <div className="flex flex-wrap items-center gap-3">
        <Button type="submit">{actionLabel}</Button>
        <p className="text-xs text-ink-muted">Recorded under your name.</p>
      </div>

      <ConfirmDialog
        open={confirming}
        title={resolving ? 'Mark this concern as resolved?' : 'Start work on this concern?'}
        confirmLabel={actionLabel}
        loading={saving}
        onConfirm={save}
        onCancel={() => setConfirming(false)}
      >
        <dl className="space-y-2 text-sm">
          <div>
            <dt className="text-label text-ink-muted">New status</dt>
            <dd>{resolving ? 'Resolved' : 'In Progress'}</dd>
          </div>
          {resolving && (
            <div>
              <dt className="text-label text-ink-muted">Shown to the resident</dt>
              <dd className="whitespace-pre-line">{remarks.trim()}</dd>
            </div>
          )}
        </dl>
        {resolving && <p className="mt-3 text-sm text-ink-muted">A resolved concern cannot be reopened or changed.</p>}
      </ConfirmDialog>
    </form>
  )
}
