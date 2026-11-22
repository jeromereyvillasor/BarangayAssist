import { useState } from 'react'
import { useForm, useWatch } from 'react-hook-form'
import { zodResolver } from '@hookform/resolvers/zod'
import { z } from 'zod'
import { Button } from '../common/Button'
import { Spinner } from '../common/Spinner'
import { Alert } from '../feedback/Alert'
import { Field } from '../forms/Field'
import { Input, Textarea } from '../forms/controls'
import { useAsync } from '../../hooks/useAsync'
import { toApiError } from '../../services/api/client'
import { eventRequestService } from '../../services/eventRequests/eventRequestService'
import type { PublicEventRequest } from '../../types/eventRequest'
import { DocumentsInput } from './DocumentsInput'
import { EventDetailsFields } from './EventDetailsFields'
import { DETAIL_FIELDS, documentsProblem, eventDetailsShape, refineEventDetails } from './eventRequestRules'

const resubmitSchema = z
  .object({
    ...eventDetailsShape(false),
    contact_email: z.union([z.literal(''), z.string().trim().email('Enter a valid email address, or leave it blank.').max(190)]),
    response_note: z.string().trim().min(10, 'Write a response of at least 10 characters.').max(1000, 'Keep the response under 1,000 characters.'),
  })
  .superRefine(refineEventDetails)

type ResubmitValues = z.infer<typeof resubmitSchema>
type FieldName = keyof ResubmitValues

interface ResubmitFormProps {
  request: PublicEventRequest
  /** The mobile number the requester used to open the request; the server verifies it again. */
  contactNumber: string
  onUpdated: (request: PublicEventRequest) => void
}

/**
 * The requester's update while the request is For Revision (E2): change the details, add
 * documents, and answer the reviewer. The barangay, organizer, and mobile number cannot change.
 *
 * The event types load first: the type select is prefilled from the stored request, and a
 * select can only show that value once its options exist.
 */
export function ResubmitForm(props: ResubmitFormProps) {
  const eventTypes = useAsync(eventRequestService.eventTypes)

  if (eventTypes.error) {
    return (
      <Alert tone="danger" title="The update form could not be loaded">
        <p>{eventTypes.error.message}</p>
        <Button variant="secondary" size="sm" className="mt-3" onClick={eventTypes.reload}>
          Try again
        </Button>
      </Alert>
    )
  }
  if (!eventTypes.data) {
    return (
      <p className="flex items-center gap-2 text-sm text-ink-muted">
        <Spinner size="sm" className="text-brand" /> Loading the update form
      </p>
    )
  }

  return <ResubmitFields {...props} eventTypes={eventTypes.data} />
}

function ResubmitFields({ request, contactNumber, onUpdated, eventTypes }: ResubmitFormProps & { eventTypes: string[] }) {
  const [documents, setDocuments] = useState<File[]>([])
  const [documentsError, setDocumentsError] = useState<string>()
  const [formError, setFormError] = useState<string | null>(null)
  const existing = request.documents.length

  const {
    register,
    handleSubmit,
    setError,
    control,
    formState: { errors, isSubmitting },
  } = useForm<ResubmitValues>({
    resolver: zodResolver(resubmitSchema),
    defaultValues: {
      event_title: request.event_title,
      event_type: request.event_type_option,
      event_type_other: request.event_type_other ?? '',
      purpose: request.purpose,
      proposed_date: request.proposed_date,
      proposed_start_time: request.proposed_start_time,
      proposed_end_time: request.proposed_end_time ?? '',
      proposed_venue: request.proposed_venue,
      expected_attendees: String(request.expected_attendees),
      contact_email: '',
      response_note: '',
    },
  })

  const eventType = useWatch({ control, name: 'event_type' })
  const purposeLength = useWatch({ control, name: 'purpose' }).length

  function chooseDocuments(files: File[]) {
    setDocuments(files)
    setDocumentsError(documentsProblem(files, existing) ?? undefined)
  }

  async function onSubmit(values: ResubmitValues) {
    setFormError(null)
    if (documentsProblem(documents, existing)) return

    try {
      onUpdated(await eventRequestService.resubmit({ ...values, reference_no: request.reference_no, contact_number: contactNumber, documents }))
    } catch (error) {
      const apiError = toApiError(error)
      const fieldErrors = Object.entries(apiError.fieldErrors)
      if (apiError.status === 422 && fieldErrors.length > 0) {
        for (const [field, messages] of fieldErrors) {
          if (field === 'documents' || field.startsWith('documents.')) setDocumentsError(messages[0])
          else if (field in resubmitSchema.shape) setError(field as FieldName, { message: messages[0] })
          else setFormError(messages[0])
        }
        setFormError((current) => current ?? 'Some fields need your attention. Review the highlighted entries.')
      } else {
        setFormError(apiError.message)
      }
    }
  }

  const detailErrors = Object.fromEntries(DETAIL_FIELDS.map((field) => [field, errors[field]?.message]))

  return (
    <form onSubmit={handleSubmit(onSubmit)} noValidate className="space-y-6" aria-label="Update your event suggestion">
      {formError && (
        <Alert tone="danger" title="Your update was not sent">
          {formError}
        </Alert>
      )}

      <Field
        label="Your response to the reviewer"
        required
        error={errors.response_note?.message}
        hint="Explain what you changed or provide the information that was asked for."
      >
        {(p) => <Textarea {...p} {...register('response_note')} rows={4} maxLength={1000} />}
      </Field>

      <div className="space-y-5 border-t border-line pt-5">
        <p className="text-sm text-ink-muted">Change only what the reviewer asked about. The barangay, organizer, and mobile number cannot be changed.</p>
        <EventDetailsFields
          bind={(name) => register(name)}
          errors={detailErrors}
          eventTypes={{ data: eventTypes, loading: false, error: null }}
          eventType={eventType}
          purposeLength={purposeLength}
        />
        <Field label="New email address" error={errors.contact_email?.message} hint="Leave blank to keep the email address you gave before.">
          {(p) => <Input {...p} {...register('contact_email')} type="email" inputMode="email" autoComplete="email" />}
        </Field>
      </div>

      <div className="border-t border-line pt-5">
        <DocumentsInput files={documents} onChange={chooseDocuments} existingCount={existing} error={documentsError} />
      </div>

      <Button type="submit" loading={isSubmitting} disabled={!!documentsError}>
        Send update
      </Button>
    </form>
  )
}
