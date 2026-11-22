import { useState, type ReactNode } from 'react'
import { useForm } from 'react-hook-form'
import { zodResolver } from '@hookform/resolvers/zod'
import { Link, useSearchParams } from 'react-router-dom'
import { z } from 'zod'
import { Badge } from '../../components/common/Badge'
import { Button } from '../../components/common/Button'
import { Container } from '../../components/common/Container'
import { PageHeader } from '../../components/common/PageHeader'
import { EventRequestTimeline } from '../../components/eventRequests/EventRequestTimeline'
import { ResubmitForm } from '../../components/eventRequests/ResubmitForm'
import { Alert } from '../../components/feedback/Alert'
import { Field } from '../../components/forms/Field'
import { Input } from '../../components/forms/controls'
import { toApiError } from '../../services/api/client'
import { eventRequestService } from '../../services/eventRequests/eventRequestService'
import type { PublicEventRequest } from '../../types/eventRequest'
import { formatDate, formatDateTime } from '../../utils/format'
import { eventRequestDecisionLabels, eventRequestStatusLabels, eventRequestStatusTones } from '../../utils/labels'

const trackSchema = z.object({
  reference_no: z.string().trim().min(1, 'Enter the reference number of your event suggestion.'),
  contact_number: z.string().trim().min(1, 'Enter the mobile number you used when submitting.'),
})

type TrackValues = z.infer<typeof trackSchema>

/** Plain-language meaning of each status for the requester. */
const statusExplanation: Record<PublicEventRequest['status'], string> = {
  submitted: 'Your suggestion has been received and is waiting for review.',
  for_review: 'Authorized personnel are reviewing your suggestion.',
  for_revision: 'Personnel need more information or changes from you before they can decide.',
  approved: 'Your suggestion has been approved. Read the remarks below for any conditions.',
  rejected: 'Your suggestion was not approved. The reason is shown below.',
}

function Detail({ label, children }: { label: string; children: ReactNode }) {
  return (
    <div className="border-b border-line py-3 sm:grid sm:grid-cols-[12rem_1fr] sm:gap-4">
      <dt className="text-label text-ink-muted">{label}</dt>
      <dd className="mt-0.5 text-sm sm:mt-0">{children}</dd>
    </div>
  )
}

function Result({ request, contactNumber, onUpdated }: { request: PublicEventRequest; contactNumber: string; onUpdated: (r: PublicEventRequest) => void }) {
  const [updating, setUpdating] = useState(false)

  return (
    <section aria-labelledby="result-heading" className="mt-10 max-w-5xl">
      <div className="flex flex-wrap items-center gap-3 border-b border-line pb-4">
        <h2 id="result-heading" className="font-mono text-xl font-semibold tracking-wide break-all">
          {request.reference_no}
        </h2>
        <Badge tone={eventRequestStatusTones[request.status]}>{eventRequestStatusLabels[request.status]}</Badge>
      </div>
      <p className="mt-3 text-sm text-ink-muted">{statusExplanation[request.status]}</p>

      {request.can_resubmit && request.revision_request && (
        <Alert tone="warning" title={eventRequestDecisionLabels[request.revision_request.type]} className="mt-6">
          <p className="whitespace-pre-line">{request.revision_request.remarks}</p>
          <p className="mt-2 text-xs text-ink-muted">Requested {formatDateTime(request.revision_request.requested_at)}</p>
          {!updating && (
            <Button size="sm" className="mt-3" onClick={() => setUpdating(true)}>
              Update your request
            </Button>
          )}
        </Alert>
      )}

      {request.can_resubmit && updating && (
        <div className="mt-6 border border-line bg-surface p-5 sm:p-6">
          <h3 className="text-heading">Update your suggestion</h3>
          <div className="mt-4">
            <ResubmitForm request={request} contactNumber={contactNumber} onUpdated={onUpdated} />
          </div>
          <Button variant="ghost" size="sm" className="mt-3" onClick={() => setUpdating(false)}>
            Cancel
          </Button>
        </div>
      )}

      <div className="mt-10 grid gap-10 lg:grid-cols-[minmax(0,1fr)_20rem]">
        <div>
          <h3 className="text-heading">Suggestion details</h3>
          <dl className="mt-3 border-t border-line">
            <Detail label="Title">{request.event_title}</Detail>
            <Detail label="Type">{request.event_type}</Detail>
            <Detail label="Barangay">{request.barangay ?? '—'}</Detail>
            <Detail label="Proposed date">
              {formatDate(request.proposed_date)}, {request.proposed_start_time}
              {request.proposed_end_time && `–${request.proposed_end_time}`}
            </Detail>
            <Detail label="Venue">{request.proposed_venue}</Detail>
            <Detail label="Expected participants">{request.expected_attendees.toLocaleString()}</Detail>
            <Detail label="Purpose">
              <span className="whitespace-pre-line">{request.purpose}</span>
            </Detail>
            <Detail label="Documents">
              {request.documents.length === 0 ? (
                <span className="text-ink-muted">None attached</span>
              ) : (
                <ul className="space-y-0.5">
                  {request.documents.map((d, i) => (
                    <li key={`${d.name}-${i}`}>{d.name}</li>
                  ))}
                </ul>
              )}
            </Detail>
            <Detail label="Submitted">{formatDateTime(request.submitted_at)}</Detail>
            <Detail label="Last update">{formatDateTime(request.last_updated_at)}</Detail>
          </dl>
        </div>

        <div>
          <h3 className="text-heading">Decisions and updates</h3>
          <div className="mt-4">
            <EventRequestTimeline
              entries={[...request.timeline].reverse().map((entry, i) => ({
                key: `${entry.updated_at}-${i}`,
                decision: entry.decision,
                status: entry.status,
                remarks: entry.remarks,
                updatedAt: entry.updated_at,
              }))}
            />
          </div>
        </div>
      </div>
    </section>
  )
}

export function EventRequestTrackPage() {
  const [params] = useSearchParams()
  const [request, setRequest] = useState<PublicEventRequest | null>(null)
  const [contactNumber, setContactNumber] = useState('')
  const [updated, setUpdated] = useState(false)
  const [formError, setFormError] = useState<{ title: string; message: string } | null>(null)

  const {
    register,
    handleSubmit,
    formState: { errors, isSubmitting },
  } = useForm<TrackValues>({
    resolver: zodResolver(trackSchema),
    defaultValues: { reference_no: params.get('ref') ?? '', contact_number: '' },
  })

  async function onSubmit(values: TrackValues) {
    setFormError(null)
    setRequest(null)
    setUpdated(false)
    try {
      setRequest(await eventRequestService.track(values.reference_no, values.contact_number))
      setContactNumber(values.contact_number)
    } catch (error) {
      const apiError = toApiError(error)
      setFormError({
        title: apiError.status === 404 ? 'No matching event suggestion' : apiError.status === 429 ? 'Please wait before trying again' : 'Tracking is unavailable',
        message: apiError.message,
      })
    }
  }

  function onUpdated(next: PublicEventRequest) {
    setRequest(next)
    setUpdated(true)
    window.scrollTo(0, 0)
  }

  return (
    <Container className="py-12">
      <PageHeader
        eyebrow="Barangay Event Suggestions"
        title="Track an Event Suggestion"
        description="Enter the reference number you received and the mobile number you used when submitting."
      />

      <form onSubmit={handleSubmit(onSubmit)} noValidate className="mt-8 max-w-5xl border border-line bg-surface p-5 sm:p-6" aria-label="Track an event suggestion">
        <div className="grid gap-5 sm:grid-cols-[1fr_1fr_auto] sm:items-start">
          <Field label="Reference number" required error={errors.reference_no?.message} hint="Example: BA-E-2026-7K4MQ9XD">
            {(p) => <Input {...p} {...register('reference_no')} autoComplete="off" className="font-mono uppercase placeholder:font-sans placeholder:normal-case" />}
          </Field>
          <Field label="Mobile number used" required error={errors.contact_number?.message}>
            {(p) => <Input {...p} {...register('contact_number')} type="tel" inputMode="tel" autoComplete="tel" />}
          </Field>
          <Button type="submit" loading={isSubmitting} className="sm:mt-[26px]">
            Track request
          </Button>
        </div>
        <p className="mt-4 text-xs text-ink-muted">
          For your privacy, the tracking page never shows the organizer&apos;s contact details or the names of the personnel who reviewed the request.
        </p>
      </form>

      {formError && (
        <Alert tone={formError.title === 'No matching event suggestion' ? 'warning' : 'danger'} title={formError.title} className="mt-6 max-w-5xl">
          {formError.message}
        </Alert>
      )}

      {updated && (
        <Alert tone="success" title="Your update was sent" className="mt-6 max-w-5xl">
          The suggestion is back with authorized personnel for review.
        </Alert>
      )}

      {request && <Result key={`${request.reference_no}-${request.last_updated_at}`} request={request} contactNumber={contactNumber} onUpdated={onUpdated} />}

      {!request && (
        <p className="mt-8 text-sm">
          Have not submitted yet?{' '}
          <Link to="/event-requests/submit" className="font-medium">
            Submit an event suggestion
          </Link>
        </p>
      )}
    </Container>
  )
}
