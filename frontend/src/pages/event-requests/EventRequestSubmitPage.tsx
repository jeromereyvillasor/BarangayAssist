import { useState, type ReactNode } from 'react'
import { useForm, useWatch } from 'react-hook-form'
import { zodResolver } from '@hookform/resolvers/zod'
import { Link } from 'react-router-dom'
import { z } from 'zod'
import { Button, ButtonLink } from '../../components/common/Button'
import { Container } from '../../components/common/Container'
import { PageHeader } from '../../components/common/PageHeader'
import { DocumentsInput } from '../../components/eventRequests/DocumentsInput'
import { EventDetailsFields } from '../../components/eventRequests/EventDetailsFields'
import { DETAIL_FIELDS, EVENT_RULES, dateFromToday, documentsProblem, eventDetailsShape, refineEventDetails } from '../../components/eventRequests/eventRequestRules'
import { Alert } from '../../components/feedback/Alert'
import { Field } from '../../components/forms/Field'
import { Input, Select } from '../../components/forms/controls'
import { useAsync } from '../../hooks/useAsync'
import { toApiError } from '../../services/api/client'
import { lookupService } from '../../services/api/lookups'
import { eventRequestService } from '../../services/eventRequests/eventRequestService'
import type { EventRequestReceipt } from '../../types/eventRequest'
import { formatDateTime } from '../../utils/format'
import { normalizePhilippineMobile } from '../../utils/phone'

const submitSchema = z
  .object({
    organizer_name: z.string().trim().min(2, 'Enter the name of the organizer or requesting group.').max(150, 'Keep the name under 150 characters.'),
    contact_number: z
      .string()
      .trim()
      .min(1, 'Enter a mobile number so the suggestion can be tracked.')
      .refine((value) => normalizePhilippineMobile(value) !== null, 'Enter a valid Philippine mobile number, for example 0917 123 4567.'),
    contact_email: z.union([z.literal(''), z.string().trim().email('Enter a valid email address, or leave it blank.').max(190)]),
    barangay_id: z.string().min(1, 'Select the barangay where the event will be held.'),
    ...eventDetailsShape(true),
  })
  .superRefine(refineEventDetails)

type SubmitValues = z.infer<typeof submitSchema>
type FieldName = keyof SubmitValues

const emptyValues: SubmitValues = {
  organizer_name: '',
  contact_number: '',
  contact_email: '',
  barangay_id: '',
  event_title: '',
  event_type: '',
  event_type_other: '',
  purpose: '',
  proposed_date: '',
  proposed_start_time: '',
  proposed_end_time: '',
  proposed_venue: '',
  expected_attendees: '',
}

function FormSection({ step, title, description, children }: { step: number; title: string; description?: string; children: ReactNode }) {
  return (
    <fieldset className="border-t border-line pt-6 first:border-t-0 first:pt-0">
      <legend className="sr-only">{title}</legend>
      <div className="mb-5 flex items-baseline gap-3">
        <span className="text-sm font-semibold text-brand tabular-nums">{String(step).padStart(2, '0')}</span>
        <div>
          <h2 className="text-heading">{title}</h2>
          {description && <p className="text-sm text-ink-muted">{description}</p>}
        </div>
      </div>
      <div className="space-y-5">{children}</div>
    </fieldset>
  )
}

function Confirmation({ receipt, onSubmitAnother }: { receipt: EventRequestReceipt; onSubmitAnother: () => void }) {
  const [copied, setCopied] = useState(false)

  async function copy() {
    try {
      await navigator.clipboard.writeText(receipt.reference_no)
      setCopied(true)
    } catch {
      setCopied(false)
    }
  }

  return (
    <Container className="py-12">
      <div className="max-w-2xl">
        <p className="text-eyebrow text-brand">Event suggestion submitted</p>
        <h1 className="text-title mt-1">Your event suggestion has been received</h1>
        <p className="mt-2 text-ink-muted">
          Submitted {formatDateTime(receipt.submitted_at)}. Authorized personnel will review it and record their decision.
        </p>

        <div className="mt-8 border border-line border-t-[3px] border-t-brand bg-surface px-6 py-5">
          <p className="text-label text-ink-muted">Reference number</p>
          <p className="mt-1 font-mono text-2xl font-semibold tracking-wide break-all text-ink sm:text-3xl" aria-live="polite">
            {receipt.reference_no}
          </p>
          <Button variant="secondary" size="sm" className="mt-4" onClick={() => void copy()}>
            {copied ? 'Copied' : 'Copy reference number'}
          </Button>
        </div>

        <Alert tone="warning" title="Keep this reference number" className="mt-6">
          You need the reference number and the mobile number you entered to track this suggestion and to send any update personnel ask for. The number cannot
          be recovered if it is lost.
        </Alert>

        <div className="mt-8 flex flex-wrap gap-3">
          <ButtonLink to={`/event-requests/track?ref=${encodeURIComponent(receipt.reference_no)}`}>Track this suggestion</ButtonLink>
          <Button variant="secondary" onClick={onSubmitAnother}>
            Submit another request
          </Button>
          <ButtonLink to="/" variant="ghost">
            Return to home
          </ButtonLink>
        </div>
      </div>
    </Container>
  )
}

export function EventRequestSubmitPage() {
  const barangays = useAsync(lookupService.barangays)
  const eventTypes = useAsync(eventRequestService.eventTypes)
  const [documents, setDocuments] = useState<File[]>([])
  const [documentsError, setDocumentsError] = useState<string>()
  const [formError, setFormError] = useState<string | null>(null)
  const [receipt, setReceipt] = useState<EventRequestReceipt | null>(null)

  const {
    register,
    handleSubmit,
    setError,
    reset,
    control,
    formState: { errors, isSubmitting },
  } = useForm<SubmitValues>({ resolver: zodResolver(submitSchema), defaultValues: emptyValues })

  const eventType = useWatch({ control, name: 'event_type' })
  const purposeLength = useWatch({ control, name: 'purpose' }).length

  function chooseDocuments(files: File[]) {
    setDocuments(files)
    setDocumentsError(documentsProblem(files) ?? undefined)
  }

  async function onSubmit(values: SubmitValues) {
    setFormError(null)
    if (documentsProblem(documents)) return

    try {
      const result = await eventRequestService.submit({ ...values, barangay_id: Number(values.barangay_id), documents })
      setReceipt(result)
      window.scrollTo(0, 0)
    } catch (error) {
      const apiError = toApiError(error)
      const fieldErrors = Object.entries(apiError.fieldErrors)
      if (apiError.status === 422 && fieldErrors.length > 0) {
        for (const [field, messages] of fieldErrors) {
          if (field === 'documents' || field.startsWith('documents.')) setDocumentsError(messages[0])
          else if (field in emptyValues) setError(field as FieldName, { message: messages[0] })
        }
        setFormError('Some fields need your attention. Review the highlighted entries.')
      } else {
        setFormError(apiError.message)
      }
    }
  }

  function submitAnother() {
    reset(emptyValues)
    setDocuments([])
    setDocumentsError(undefined)
    setFormError(null)
    setReceipt(null)
    window.scrollTo(0, 0)
  }

  if (receipt) {
    return <Confirmation receipt={receipt} onSubmitAnother={submitAnother} />
  }

  const detailErrors = Object.fromEntries(DETAIL_FIELDS.map((field) => [field, errors[field]?.message]))

  return (
    <Container className="py-12">
      <PageHeader
        eyebrow="Barangay Event Suggestions"
        title="Submit a Barangay Event Suggestion"
        description="Ask the LGU or your barangay to evaluate a planned community event or activity. No account is needed."
      />

      <Alert tone="info" title="Submitting does not mean approval" className="mt-6 max-w-3xl">
        Authorized personnel review every suggestion and record an approval, a rejection, or a request for more information. An online request does not
        reserve a venue or guarantee funding, equipment, or other resources.
      </Alert>

      <div className="mt-10 grid gap-12 lg:grid-cols-[minmax(0,1fr)_18rem]">
        <form onSubmit={handleSubmit(onSubmit)} noValidate className="max-w-3xl space-y-8" aria-label="Event suggestion form">
          {formError && (
            <Alert tone="danger" title="The event suggestion was not submitted">
              {formError}
            </Alert>
          )}

          <FormSection step={1} title="Organizer and contact" description="Used by personnel to follow up and to verify tracking.">
            <Field label="Organizer or requesting group" required error={errors.organizer_name?.message} hint="Your full name, or the name of your group or organization.">
              {(p) => <Input {...p} {...register('organizer_name')} autoComplete="organization" />}
            </Field>
            <div className="grid gap-5 sm:grid-cols-2">
              <Field label="Mobile number" required error={errors.contact_number?.message} hint="Example: 0917 123 4567">
                {(p) => <Input {...p} {...register('contact_number')} type="tel" inputMode="tel" autoComplete="tel" />}
              </Field>
              <Field label="Email address" error={errors.contact_email?.message}>
                {(p) => <Input {...p} {...register('contact_email')} type="email" inputMode="email" autoComplete="email" />}
              </Field>
            </div>
          </FormSection>

          <FormSection step={2} title="Event or activity details">
            <Field
              label="Barangay"
              required
              error={errors.barangay_id?.message ?? (barangays.error ? 'The barangay list could not be loaded.' : undefined)}
            >
              {(p) => (
                <Select {...p} {...register('barangay_id')} disabled={barangays.loading || !!barangays.error}>
                  <option value="">{barangays.loading ? 'Loading barangays…' : 'Select barangay'}</option>
                  {barangays.data?.map((b) => (
                    <option key={b.barangay_id} value={b.barangay_id}>
                      {b.barangay_name}
                    </option>
                  ))}
                </Select>
              )}
            </Field>
            {(barangays.error || eventTypes.error) && (
              <Button
                variant="secondary"
                size="sm"
                onClick={() => {
                  barangays.reload()
                  eventTypes.reload()
                }}
              >
                Reload lists
              </Button>
            )}
            <EventDetailsFields
              bind={(name) => register(name)}
              errors={detailErrors}
              eventTypes={eventTypes}
              eventType={eventType}
              purposeLength={purposeLength}
              minDate={dateFromToday(EVENT_RULES.minLeadDays)}
              maxDate={dateFromToday(EVENT_RULES.maxAdvanceDays)}
            />
          </FormSection>

          <FormSection step={3} title="Supporting documents" description="Attach letters, endorsements, or program details if you have them.">
            <DocumentsInput files={documents} onChange={chooseDocuments} error={documentsError} />
          </FormSection>

          <div className="space-y-4 border-t border-line pt-6">
            {/* Interim notice pending LGU and Data Protection Officer approval (E13). */}
            <p className="max-w-2xl text-xs text-ink-muted">
              The information you provide is used only to evaluate this event suggestion by authorized LGU and barangay personnel. Your contact details are
              never shown on the tracking page.
            </p>
            <Button type="submit" size="lg" loading={isSubmitting} disabled={!!documentsError}>
              Submit event suggestion
            </Button>
          </div>
        </form>

        <aside className="space-y-6 text-sm lg:border-l lg:border-line lg:pl-8">
          <div>
            <h2 className="font-semibold">What happens next</h2>
            <ol className="mt-2 list-decimal space-y-1.5 pl-4 text-ink-muted">
              <li>You receive a reference number.</li>
              <li>Authorized personnel review the suggestion.</li>
              <li>They approve it, reject it with a reason, or ask you for more information or changes.</li>
              <li>You follow the decision with your reference and mobile number.</li>
            </ol>
          </div>
          <div>
            <h2 className="font-semibold">Dates and requirements</h2>
            <p className="mt-2 text-ink-muted">
              Choose a date at least {EVENT_RULES.minLeadDays} days and at most one year from today. These limits and the event types are interim and may
              change once confirmed by the LGU.
            </p>
          </div>
          <p>
            <Link to="/event-requests/track" className="font-medium">
              Already submitted? Track an event suggestion
            </Link>
          </p>
        </aside>
      </div>
    </Container>
  )
}
