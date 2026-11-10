import { useState, type FormEvent } from 'react'
import { Link } from 'react-router-dom'
import { Button } from '../common/Button'
import { Alert } from '../feedback/Alert'
import { ConfirmDialog } from '../feedback/ConfirmDialog'
import { Field } from '../forms/Field'
import { Select, Textarea } from '../forms/controls'
import { useAsync } from '../../hooks/useAsync'
import { toApiError } from '../../services/api/client'
import { lookupService } from '../../services/api/lookups'
import { concernService } from '../../services/concerns/concernService'
import { toast } from '../../store/toastStore'
import type { ReviewDecision, StaffConcernDetail } from '../../types/concern'

interface ReviewDecisionFormProps {
  concern: StaffConcernDetail
  isAdministrator: boolean
  onSaved: (concern: StaffConcernDetail) => void
  onReload: () => void
}

type FieldName = 'category_id' | 'office_id' | 'personnel_id' | 'remarks'

/**
 * The reviewer's final decision (research Figure 3.9). The category alone confirms
 * the classification; adding an office and personnel also makes the initial
 * assignment. Only configured destinations and assignable personnel are offered,
 * and nothing is saved until the reviewer confirms. The server re-checks everything.
 */
export function ReviewDecisionForm({ concern, isAdministrator, onSaved, onReload }: ReviewDecisionFormProps) {
  const ai = concern.ai_recommendation
  const suggestion = ai?.has_suggestion ? ai : null
  const categories = useAsync(lookupService.categories)

  const [categoryId, setCategoryId] = useState(concern.category_id ? String(concern.category_id) : '')
  const [assign, setAssign] = useState(false)
  const [officeId, setOfficeId] = useState('')
  const [personnelId, setPersonnelId] = useState('')
  const [remarks, setRemarks] = useState('')
  const [errors, setErrors] = useState<Partial<Record<FieldName, string>>>({})
  const [formError, setFormError] = useState<{ message: string; conflict: boolean } | null>(null)
  const [confirming, setConfirming] = useState(false)
  const [saving, setSaving] = useState(false)

  const options = useAsync(
    () => (categoryId ? concernService.routingOptions(concern.concern_id, Number(categoryId)) : Promise.resolve(null)),
    [categoryId],
  )
  const currentOptions = options.data && String(options.data.category_id) === categoryId ? options.data : null
  const destinations = currentOptions?.destinations ?? []
  const destination = destinations.find((d) => String(d.office.office_id) === officeId)
  const personnelChoices = destination?.personnel ?? []
  const canAssign = destinations.some((d) => d.personnel.length > 0)

  const differs =
    suggestion !== null &&
    categoryId !== '' &&
    (Number(categoryId) !== suggestion.category?.category_id ||
      (assign && officeId !== '' && Number(officeId) !== suggestion.office?.office_id) ||
      (assign && personnelId !== '' && suggestion.personnel !== null && Number(personnelId) !== suggestion.personnel.personnel_id))

  function changeCategory(value: string) {
    setCategoryId(value)
    setOfficeId('')
    setPersonnelId('')
    setAssign(false)
    setErrors({})
  }

  function changeOffice(value: string) {
    setOfficeId(value)
    const chosen = destinations.find((d) => String(d.office.office_id) === value)
    setPersonnelId(chosen?.default_personnel_id ? String(chosen.default_personnel_id) : '')
  }

  /** Fills in the suggestion; the destination only while it is still configured and has assignable personnel. */
  async function applySuggestion() {
    if (!suggestion?.category) return
    const id = suggestion.category.category_id
    changeCategory(String(id))
    if (!suggestion.office) return

    try {
      const current = await concernService.routingOptions(concern.concern_id, id)
      const match = current.destinations.find((d) => d.office.office_id === suggestion.office?.office_id)
      if (!match || match.personnel.length === 0) return
      const suggestedPersonnel = match.personnel.find((p) => p.personnel_id === suggestion.personnel?.personnel_id)
      setAssign(true)
      setOfficeId(String(match.office.office_id))
      setPersonnelId(String(suggestedPersonnel?.personnel_id ?? match.default_personnel_id ?? ''))
    } catch {
      // The destination list below shows its own loading error.
    }
  }

  function validate(): boolean {
    const next: Partial<Record<FieldName, string>> = {}
    if (!categoryId) next.category_id = 'Select a category.'
    if (assign && !officeId) next.office_id = 'Select the office for the assignment.'
    if (assign && !personnelId) next.personnel_id = 'Select the personnel to assign.'
    if (differs && !remarks.trim()) next.remarks = 'Explain why your decision differs from the AI suggestion.'
    if (remarks.trim().length > 500) next.remarks = 'Keep the remarks under 500 characters.'
    setErrors(next)
    return Object.keys(next).length === 0
  }

  function submit(e: FormEvent) {
    e.preventDefault()
    setFormError(null)
    if (validate()) setConfirming(true)
  }

  async function save() {
    const decision: ReviewDecision = {
      ai_id: ai?.ai_id ?? null,
      category_id: Number(categoryId),
      office_id: assign ? Number(officeId) : null,
      personnel_id: assign ? Number(personnelId) : null,
      remarks: remarks.trim() || null,
    }
    setSaving(true)
    try {
      const updated = await concernService.review(concern.concern_id, decision)
      toast.success(assign ? 'Classification confirmed and concern assigned.' : 'Classification saved.')
      setConfirming(false)
      setRemarks('')
      onSaved(updated)
    } catch (error) {
      const apiError = toApiError(error)
      setConfirming(false)
      const fieldErrors: Partial<Record<FieldName, string>> = {}
      for (const [field, messages] of Object.entries(apiError.fieldErrors)) {
        if (['category_id', 'office_id', 'personnel_id', 'remarks'].includes(field)) fieldErrors[field as FieldName] = messages[0]
      }
      setErrors(fieldErrors)
      if (Object.keys(fieldErrors).length === 0) setFormError({ message: apiError.message, conflict: apiError.status === 409 })
    } finally {
      setSaving(false)
    }
  }

  const categoryName = categories.data?.find((c) => String(c.category_id) === categoryId)?.category_name
  const personnelName = personnelChoices.find((p) => String(p.personnel_id) === personnelId)?.full_name

  return (
    <form onSubmit={submit} noValidate aria-label="Review decision" className="space-y-5">
      {formError && (
        <Alert tone={formError.conflict ? 'warning' : 'danger'} title={formError.conflict ? 'This concern changed.' : 'The decision was not saved.'}>
          <p>{formError.message}</p>
          {formError.conflict && (
            <Button variant="secondary" size="sm" className="mt-3" onClick={onReload}>
              Reload concern
            </Button>
          )}
        </Alert>
      )}

      {suggestion?.category && (
        <div>
          <Button variant="secondary" size="sm" onClick={applySuggestion} disabled={suggestion.category.status !== 'active'}>
            Use AI suggestion
          </Button>
          <p className="mt-1.5 text-xs text-ink-muted">
            {suggestion.category.status === 'active'
              ? 'Fills in the suggested category and, when still configured, the suggested destination. Check each field before saving.'
              : 'The suggested category is no longer active. Choose a category.'}
          </p>
        </div>
      )}

      <Field label="Category" required error={errors.category_id}>
        {(p) => (
          <Select {...p} value={categoryId} onChange={(e) => changeCategory(e.target.value)} disabled={categories.loading}>
            <option value="">{categories.loading ? 'Loading categories…' : 'Select a category'}</option>
            {categories.data?.map((c) => (
              <option key={c.category_id} value={c.category_id}>
                {c.category_name}
              </option>
            ))}
          </Select>
        )}
      </Field>
      {categories.error && <p className="text-sm text-danger">The categories could not be loaded. {categories.error.message}</p>}

      {categoryId && (
        <fieldset className="border-t border-line pt-4">
          <legend className="text-label pr-2 text-ink">Initial assignment</legend>

          {options.loading && !currentOptions && <p className="mt-2 text-sm text-ink-muted">Loading configured destinations…</p>}
          {options.error && (
            <p className="mt-2 text-sm text-danger">
              The destinations could not be loaded. {options.error.message}{' '}
              <button type="button" className="font-medium underline" onClick={options.reload}>
                Try again
              </button>
            </p>
          )}

          {currentOptions && !canAssign && (
            <Alert tone="info" className="mt-2">
              {destinations.length === 0
                ? 'No routing destination is configured for this category in this barangay, so the concern cannot be assigned yet. You can still save the category.'
                : 'The configured offices for this category have no personnel who can be assigned yet. You can still save the category.'}
              {isAdministrator && (
                <>
                  {' '}
                  <Link to={destinations.length === 0 ? '/staff/admin/routing' : '/staff/admin/personnel'} className="font-medium">
                    {destinations.length === 0 ? 'Open Routing destinations' : 'Open Personnel'}
                  </Link>
                </>
              )}
            </Alert>
          )}

          {currentOptions && canAssign && (
            <div className="mt-2 space-y-4">
              <label className="flex items-start gap-2 text-sm">
                <input
                  type="checkbox"
                  className="mt-0.5 size-4 accent-brand"
                  checked={assign}
                  onChange={(e) => {
                    setAssign(e.target.checked)
                    if (!e.target.checked) {
                      setOfficeId('')
                      setPersonnelId('')
                    }
                  }}
                />
                <span>Assign this concern now (the classification is fixed after assignment)</span>
              </label>

              {assign && (
                <div className="grid gap-4 sm:grid-cols-2">
                  <Field label="Office" required error={errors.office_id}>
                    {(p) => (
                      <Select {...p} value={officeId} onChange={(e) => changeOffice(e.target.value)}>
                        <option value="">Select an office</option>
                        {destinations.map((d) => (
                          <option key={d.office.office_id} value={d.office.office_id} disabled={d.personnel.length === 0}>
                            {d.office.office_name}
                            {d.scope === 'barangay' ? ' (barangay rule)' : ''}
                            {d.personnel.length === 0 ? ' (no assignable personnel)' : ''}
                          </option>
                        ))}
                      </Select>
                    )}
                  </Field>
                  <Field label="Personnel" required error={errors.personnel_id}>
                    {(p) => (
                      <Select {...p} value={personnelId} onChange={(e) => setPersonnelId(e.target.value)} disabled={!destination}>
                        <option value="">{destination ? 'Select personnel' : 'Select an office first'}</option>
                        {personnelChoices.map((person) => (
                          <option key={person.personnel_id} value={person.personnel_id}>
                            {person.full_name} · {person.position}
                          </option>
                        ))}
                      </Select>
                    )}
                  </Field>
                </div>
              )}
            </div>
          )}
        </fieldset>
      )}

      <Field
        label="Remarks"
        required={differs}
        error={errors.remarks}
        hint={differs ? 'Required: your decision differs from the AI suggestion.' : 'Internal note for staff. Not shown to the resident.'}
      >
        {(p) => <Textarea {...p} rows={3} maxLength={500} value={remarks} onChange={(e) => setRemarks(e.target.value)} />}
      </Field>

      <div className="flex flex-wrap items-center gap-3">
        <Button type="submit">{assign ? 'Confirm and assign' : 'Save classification'}</Button>
        <p className="text-xs text-ink-muted">Recorded under your name.</p>
      </div>

      <ConfirmDialog
        open={confirming}
        title={assign ? 'Confirm classification and assignment' : 'Save classification'}
        confirmLabel={assign ? 'Confirm and assign' : 'Save classification'}
        loading={saving}
        onConfirm={save}
        onCancel={() => setConfirming(false)}
      >
        <dl className="space-y-2 text-sm">
          <div>
            <dt className="text-label text-ink-muted">Category</dt>
            <dd>{categoryName}</dd>
          </div>
          <div>
            <dt className="text-label text-ink-muted">Initial assignment</dt>
            <dd>{assign ? `${destination?.office.office_name} — ${personnelName}` : 'Not yet. The concern stays For Review.'}</dd>
          </div>
          {suggestion && (
            <div>
              <dt className="text-label text-ink-muted">Compared with the AI suggestion</dt>
              <dd>{differs ? 'Changed from the AI suggestion' : 'Matches the AI suggestion'}</dd>
            </div>
          )}
        </dl>
        {assign && <p className="mt-3 text-sm text-ink-muted">After assignment the classification can no longer be changed here.</p>}
      </ConfirmDialog>
    </form>
  )
}
