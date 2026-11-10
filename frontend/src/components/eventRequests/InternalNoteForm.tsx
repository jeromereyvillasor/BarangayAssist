import { useState, type FormEvent } from 'react'
import { Button } from '../common/Button'
import { Field } from '../forms/Field'
import { Textarea } from '../forms/controls'
import { toApiError } from '../../services/api/client'
import { eventRequestService } from '../../services/eventRequests/eventRequestService'
import { toast } from '../../store/toastStore'

/** Staff-only internal note (E1): never shown to the requester and never changes the status. */
export function InternalNoteForm({ eventRequestId, onAdded }: { eventRequestId: number; onAdded: () => void }) {
  const [note, setNote] = useState('')
  const [error, setError] = useState<string>()
  const [saving, setSaving] = useState(false)

  async function submit(e: FormEvent) {
    e.preventDefault()
    const text = note.trim()
    if (text.length < 3) {
      setError('Write a note of at least 3 characters.')
      return
    }
    setSaving(true)
    try {
      await eventRequestService.addNote(eventRequestId, text)
      setNote('')
      setError(undefined)
      toast.success('Internal note added.')
      onAdded()
    } catch (err) {
      const apiError = toApiError(err)
      setError(apiError.fieldErrors.note?.[0] ?? apiError.message)
    } finally {
      setSaving(false)
    }
  }

  return (
    <form onSubmit={submit} noValidate className="space-y-3" aria-label="Add an internal note">
      <Field label="Internal note" error={error} hint="Visible only to authorized staff. Never shown to the requester." showOptional={false}>
        {(p) => <Textarea {...p} rows={3} maxLength={2000} value={note} onChange={(e) => setNote(e.target.value)} />}
      </Field>
      <Button type="submit" variant="secondary" size="sm" loading={saving}>
        Add internal note
      </Button>
    </form>
  )
}
