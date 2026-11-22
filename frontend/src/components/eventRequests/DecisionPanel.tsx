import { useId, useState } from 'react'
import { Button } from '../common/Button'
import { Alert } from '../feedback/Alert'
import { ConfirmDialog } from '../feedback/ConfirmDialog'
import { Field } from '../forms/Field'
import { Textarea } from '../forms/controls'
import { toApiError } from '../../services/api/client'
import { eventRequestService } from '../../services/eventRequests/eventRequestService'
import { toast } from '../../store/toastStore'
import type { EventRequestAction, StaffEventRequestDetail } from '../../types/eventRequest'
import { eventRequestActionLabels, eventRequestStatusLabels } from '../../utils/labels'

/** What each action does, in plain language. */
const descriptions: Record<EventRequestAction, string> = {
  start_review: 'Mark the suggestion as under review. The submitter sees "For Review".',
  request_information: 'Ask the submitter for more details or documents. The suggestion waits for their update.',
  request_revision: 'Ask the submitter to change the suggestion details. The suggestion waits for their update.',
  approve: 'Record the approval. This decision is final.',
  reject: 'Record the rejection with a reason. This decision is final.',
}

const REMARKS_REQUIRED: EventRequestAction[] = ['request_information', 'request_revision', 'reject']

function remarksLabel(action: EventRequestAction | ''): string {
  if (action === 'reject') return 'Reason for rejection'
  if (action === 'request_information' || action === 'request_revision') return 'What the submitter needs to provide or change'
  if (action === 'approve') return 'Conditions or remarks'
  return 'Remarks'
}

interface DecisionPanelProps {
  request: StaffEventRequestDetail
  onChanged: () => void
}

/**
 * Reviewer decisions (research FR 126–127). Only the actions the server allows in the current
 * status are offered. Nothing is saved until the reviewer confirms; a request that changed in the
 * meantime is refused by the server (409) and must be reloaded.
 */
export function DecisionPanel({ request, onChanged }: DecisionPanelProps) {
  const groupId = useId()
  const [action, setAction] = useState<EventRequestAction | ''>('')
  const [remarks, setRemarks] = useState('')
  const [remarksError, setRemarksError] = useState<string>()
  const [formError, setFormError] = useState<{ message: string; conflict: boolean } | null>(null)
  const [confirming, setConfirming] = useState(false)
  const [saving, setSaving] = useState(false)

  const required = action !== '' && REMARKS_REQUIRED.includes(action)

  if (request.allowed_actions.length === 0) {
    return (
      <p className="text-sm text-ink-muted">
        A final decision ({eventRequestStatusLabels[request.status]}) has been recorded. It cannot be changed. You can still add internal notes.
      </p>
    )
  }

  function review() {
    setFormError(null)
    if (!action) {
      setFormError({ message: 'Choose a decision.', conflict: false })
      return
    }
    const text = remarks.trim()
    if (required && text.length < 10) {
      setRemarksError(text.length === 0 ? (action === 'reject' ? 'Give the reason for rejecting the suggestion.' : 'Explain what the submitter needs to provide or change.') : 'Write at least 10 characters so the submitter understands the decision.')
      return
    }
    if (text.length > 1000) {
      setRemarksError('Keep the remarks under 1,000 characters.')
      return
    }
    setRemarksError(undefined)
    setConfirming(true)
  }

  async function save() {
    if (!action) return
    setSaving(true)
    try {
      await eventRequestService.decide(request.event_request_id, action, remarks, request.latest_history_id)
      toast.success(`Decision recorded: ${eventRequestActionLabels[action]}.`)
      setConfirming(false)
      onChanged()
    } catch (error) {
      const apiError = toApiError(error)
      setConfirming(false)
      if (apiError.fieldErrors.remarks) setRemarksError(apiError.fieldErrors.remarks[0])
      else setFormError({ message: apiError.message, conflict: apiError.status === 409 })
    } finally {
      setSaving(false)
    }
  }

  return (
    <div className="space-y-4">
      {request.status === 'for_revision' && (
        <p className="text-sm text-ink-muted">Waiting for the submitter&apos;s update. You can still reject the suggestion, with a reason, if no update is received.</p>
      )}

      {formError && (
        <Alert tone={formError.conflict ? 'warning' : 'danger'} title={formError.conflict ? 'This suggestion changed' : 'The decision was not recorded'}>
          <p>{formError.message}</p>
          {formError.conflict && (
            <Button variant="secondary" size="sm" className="mt-3" onClick={onChanged}>
              Reload request
            </Button>
          )}
        </Alert>
      )}

      <fieldset>
        <legend className="text-label text-ink">Decision</legend>
        <div className="mt-2 space-y-2">
          {request.allowed_actions.map((option) => (
            <label key={option} className="flex cursor-pointer items-start gap-3 border border-line bg-surface p-3 has-checked:border-brand">
              <input
                type="radio"
                name={groupId}
                value={option}
                checked={action === option}
                onChange={() => {
                  setAction(option)
                  setRemarksError(undefined)
                }}
                className="mt-1 size-4 accent-brand"
              />
              <span>
                <span className="block text-sm font-medium">{eventRequestActionLabels[option]}</span>
                <span className="block text-xs text-ink-muted">{descriptions[option]}</span>
              </span>
            </label>
          ))}
        </div>
      </fieldset>

      <Field
        label={remarksLabel(action)}
        required={required}
        error={remarksError}
        hint="Shown to the submitter on the tracking page. Your name is not shown to them."
      >
        {(p) => <Textarea {...p} rows={4} maxLength={1000} value={remarks} onChange={(e) => setRemarks(e.target.value)} />}
      </Field>

      <Button onClick={review} disabled={!action}>
        Record decision
      </Button>

      <ConfirmDialog
        open={confirming}
        title={action ? `${eventRequestActionLabels[action]} this suggestion?` : 'Record decision'}
        confirmLabel={action ? eventRequestActionLabels[action] : 'Record decision'}
        destructive={action === 'reject'}
        loading={saving}
        onConfirm={() => void save()}
        onCancel={() => setConfirming(false)}
      >
        <p className="text-sm">{action && descriptions[action]}</p>
        {remarks.trim() && (
          <div className="mt-3">
            <p className="text-label text-ink-muted">Remarks the submitter will see</p>
            <p className="mt-1 text-sm whitespace-pre-line">{remarks.trim()}</p>
          </div>
        )}
        <p className="mt-3 text-xs text-ink-muted">Recorded under your name for {request.reference_no}.</p>
      </ConfirmDialog>
    </div>
  )
}
