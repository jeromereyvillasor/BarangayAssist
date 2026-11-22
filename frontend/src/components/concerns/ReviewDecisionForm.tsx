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
 * The reviewer's final decision (research Figure 3.9). The reviewer confirms or corrects
 * the category; the system then routes it automatically to the one municipal office
 * configured for that category, which the reviewer cannot change. The reviewer may also
 * assign personnel of that office now. Missing or ambiguous routing blocks assignment.
 * Nothing is saved until the reviewer confirms, and the server re-checks everything.
 */
export function ReviewDecisionForm({ concern, isAdministrator, onSaved, onReload }: ReviewDecisionFormProps) {
  const ai = concern.ai_recommendation
  const suggestion = ai?.has_suggestion ? ai : null
  const categories = useAsync(lookupService.categories)

  const [categoryId, setCategoryId] = useState(concern.category_id ? String(concern.category_id) : '')
  const [assign, setAssign] = useState(false)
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
  const routing = currentOptions?.routing ?? null
  const destination = currentOptions?.destinations[0] ?? null
  const personnelChoices = destination?.personnel ?? []
  const canAssign = destination !== null && personnelChoices.length > 0

  // The office is routed, not chosen, so only the category and the personnel are compared.
  const differs =
    suggestion !== null &&
    categoryId !== '' &&
    (Number(categoryId) !== suggestion.category?.category_id ||
      (assign && personnelId !== '' && suggestion.personnel !== null && Number(personnelId) !== suggestion.personnel.personnel_id))

  function changeCategory(value: string) {
    setCategoryId(value)
    setPersonnelId('')
    setAssign(false)
    setErrors({})
  }

  function startAssigning(checked: boolean) {
    setAssign(checked)
    // The routing rule's default personnel is only a suggestion the reviewer can change.
    setPersonnelId(checked && destination?.default_personnel_id ? String(destination.default_personnel_id) : '')
  }

  /** Fills in the suggested category and, when the route has them, the suggested personnel. */
  async function applySuggestion() {
    if (!suggestion?.category) return
    const id = suggestion.category.category_id
    changeCategory(String(id))

    try {
      const current = await concernService.routingOptions(concern.concern_id, id)
      const routed = current.destinations[0]
      if (!routed || routed.personnel.length === 0) return
      const suggestedPersonnel = routed.personnel.find((p) => p.personnel_id === suggestion.personnel?.personnel_id)
      setAssign(true)
      setPersonnelId(String(suggestedPersonnel?.personnel_id ?? routed.default_personnel_id ?? ''))
    } catch {
      // The routing section below shows its own loading error.
    }
  }

  function validate(): boolean {
    const next: Partial<Record<FieldName, string>> = {}
    if (!categoryId) next.category_id = 'Select a category.'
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
      // The routed office; the server checks that it is still the route.
      office_id: assign && destination ? destination.office.office_id : null,
      personnel_id: assign ? Number(personnelId) : null,
      remarks: remarks.trim() || null,
    }
    setSaving(true)
    try {
      const updated = await concernService.review(concern.concern_id, decision)
      toast.success(assign ? 'Classification confirmed and concern assigned.' : updated.routing?.status === 'routed' ? 'Classification saved and concern routed.' : 'Classification saved. The concern could not be routed.')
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
      // Routing missing or ambiguous: the server kept the confirmed category and refused
      // only the assignment, so the reviewer reloads to see the saved state.
      if (fieldErrors.office_id) {
        setErrors({})
        setFormError({ message: fieldErrors.office_id, conflict: true })
        return
      }
      setErrors(fieldErrors)
      if (Object.keys(fieldErrors).length === 0) setFormError({ message: apiError.message, conflict: apiError.status === 409 })
    } finally {
      setSaving(false)
    }
  }

  const categoryName = categories.data?.find((c) => String(c.category_id) === categoryId)?.category_name
  const personnelName = personnelChoices.find((p) => String(p.personnel_id) === personnelId)?.full_name
  const routedOffice = routing?.office?.office_name ?? null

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
              ? 'Fills in the suggested category and, when that category is routed, the suggested personnel. Check each field before saving.'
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
        <fieldset className="border-t border-line pt-4" aria-busy={options.loading}>
          <legend className="text-label pr-2 text-ink">Routing and assignment</legend>

          {options.loading && !currentOptions && <p className="mt-2 text-sm text-ink-muted">Finding the routed office…</p>}
          {options.error && (
            <p className="mt-2 text-sm text-danger">
              The routing could not be loaded. {options.error.message}{' '}
              <button type="button" className="font-medium underline" onClick={options.reload}>
                Try again
              </button>
            </p>
          )}

          {routing && routing.status === 'routed' && (
            <div className="mt-2 border border-line bg-subtle px-4 py-3 text-sm">
              <p className="text-label text-ink-muted">Routed to</p>
              <p className="mt-0.5 font-medium">{routedOffice}</p>
              <p className="text-xs text-ink-muted">Set automatically from the category for every barangay. It cannot be changed here.</p>
            </div>
          )}

          {routing && routing.status !== 'routed' && (
            <Alert tone={routing.status === 'ambiguous' ? 'danger' : 'warning'} title={routing.status === 'ambiguous' ? 'Routing is ambiguous' : 'No route for this category'} className="mt-2">
              <p>{routing.message}</p>
              <p className="mt-1">This concern cannot be assigned until the routing is fixed. You can still save the category; the problem is recorded for staff.</p>
              {isAdministrator && (
                <Link to="/staff/admin/routing" className="mt-1 inline-block font-medium">
                  Open Routing destinations
                </Link>
              )}
            </Alert>
          )}

          {routing?.status === 'routed' && !canAssign && (
            <Alert tone="info" className="mt-3">
              {routedOffice} has no personnel who can be assigned yet. You can still save the category.
              {isAdministrator && (
                <>
                  {' '}
                  <Link to="/staff/admin/personnel" className="font-medium">
                    Open Personnel
                  </Link>
                </>
              )}
            </Alert>
          )}

          {canAssign && (
            <div className="mt-3 space-y-4">
              <label className="flex items-start gap-2 text-sm">
                <input type="checkbox" className="mt-0.5 size-4 accent-brand" checked={assign} onChange={(e) => startAssigning(e.target.checked)} />
                <span>Assign personnel of {routedOffice} now (the classification is fixed after assignment)</span>
              </label>

              {assign && (
                <Field
                  label="Personnel"
                  required
                  error={errors.personnel_id ?? errors.office_id}
                  hint={destination?.default_personnel_id ? 'The routing rule suggests someone; you can choose anyone listed.' : `Personnel of ${routedOffice} who can be assigned.`}
                >
                  {(p) => (
                    <Select {...p} value={personnelId} onChange={(e) => setPersonnelId(e.target.value)}>
                      <option value="">Select personnel</option>
                      {personnelChoices.map((person) => (
                        <option key={person.personnel_id} value={person.personnel_id}>
                          {person.full_name} · {person.position}
                          {person.personnel_id === destination?.default_personnel_id ? ' (suggested)' : ''}
                        </option>
                      ))}
                    </Select>
                  )}
                </Field>
              )}
            </div>
          )}

          {!assign && errors.office_id && <p className="mt-2 text-[13px] text-danger">{errors.office_id}</p>}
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
            <dt className="text-label text-ink-muted">Routed to</dt>
            <dd>{routing?.status === 'routed' ? routedOffice : 'Not routed. The concern stays For Review until the routing is fixed.'}</dd>
          </div>
          <div>
            <dt className="text-label text-ink-muted">Initial assignment</dt>
            <dd>{assign ? personnelName : 'Not yet. The concern stays For Review.'}</dd>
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
