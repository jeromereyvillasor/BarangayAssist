import type { ReactNode } from 'react'
import { Link, useParams } from 'react-router-dom'
import { Badge } from '../../../components/common/Badge'
import { Button, ButtonLink } from '../../../components/common/Button'
import { Spinner } from '../../../components/common/Spinner'
import { DecisionPanel } from '../../../components/eventRequests/DecisionPanel'
import { EventRequestTimeline } from '../../../components/eventRequests/EventRequestTimeline'
import { InternalNoteForm } from '../../../components/eventRequests/InternalNoteForm'
import { Alert } from '../../../components/feedback/Alert'
import { useAsync } from '../../../hooks/useAsync'
import { eventRequestService } from '../../../services/eventRequests/eventRequestService'
import type { StaffEventRequestDetail } from '../../../types/eventRequest'
import { formatDate, formatDateTime, formatFileSize } from '../../../utils/format'
import { eventRequestStatusLabels, eventRequestStatusTones } from '../../../utils/labels'

function Section({ title, children, aside }: { title: string; children: ReactNode; aside?: ReactNode }) {
  return (
    <section className="border-t border-line pt-6">
      <div className="mb-4 flex items-baseline justify-between gap-4">
        <h2 className="text-heading">{title}</h2>
        {aside}
      </div>
      {children}
    </section>
  )
}

function Detail({ label, children }: { label: string; children: ReactNode }) {
  return (
    <div className="border-b border-line py-3 sm:grid sm:grid-cols-[11rem_1fr] sm:gap-4">
      <dt className="text-label text-ink-muted">{label}</dt>
      <dd className="mt-0.5 text-sm sm:mt-0">{children}</dd>
    </div>
  )
}

function Documents({ request }: { request: StaffEventRequestDetail }) {
  if (request.attachments.length === 0) {
    return <p className="text-sm text-ink-muted">No documents were attached.</p>
  }

  return (
    <ul className="divide-y divide-line border-y border-line">
      {request.attachments.map((a) => {
        const pdf = a.mime_type === 'application/pdf'
        return (
          <li key={a.attachment_id} className="flex flex-col gap-2 py-3 sm:flex-row sm:items-center sm:justify-between">
            <div className="min-w-0">
              <p className="truncate text-sm font-medium">{a.original_name}</p>
              <p className="text-xs text-ink-muted">
                {pdf ? 'PDF' : 'Image'} · {formatFileSize(a.file_size)} · Uploaded {formatDateTime(a.uploaded_at)}
              </p>
            </div>
            <a
              href={a.url}
              target={pdf ? undefined : '_blank'}
              rel="noopener noreferrer"
              className="inline-flex h-8 shrink-0 items-center self-start rounded-md border border-line-strong bg-surface px-3 text-[13px] font-medium text-ink no-underline hover:border-brand hover:text-brand sm:self-auto"
              aria-label={`${pdf ? 'Download' : 'Open'} ${a.original_name}`}
            >
              {pdf ? 'Download' : 'Open in new tab'}
            </a>
          </li>
        )
      })}
    </ul>
  )
}

function EventRequestDetail({ request, onChanged }: { request: StaffEventRequestDetail; onChanged: () => void }) {
  return (
    <>
      <div className="flex flex-col gap-3 border-b border-line pb-6 sm:flex-row sm:items-end sm:justify-between">
        <div className="min-w-0">
          <p className="text-eyebrow text-brand">Barangay event suggestion</p>
          <h1 className="mt-1 text-2xl font-semibold">{request.event_title}</h1>
          <p className="mt-1 font-mono text-sm tracking-wide break-all text-ink-muted">{request.reference_no}</p>
          <p className="mt-1 text-sm text-ink-muted">Submitted {formatDateTime(request.submitted_at)}</p>
        </div>
        <Badge tone={eventRequestStatusTones[request.status]} className="self-start sm:self-auto">
          {eventRequestStatusLabels[request.status]}
        </Badge>
      </div>

      <div className="mt-6 grid gap-10 lg:grid-cols-[minmax(0,1fr)_22rem]">
        <div className="space-y-8">
          <Section title="Suggestion">
            <dl className="border-t border-line">
              <Detail label="Type">{request.event_type}</Detail>
              <Detail label="Barangay">{request.barangay.barangay_name ?? '—'}</Detail>
              <Detail label="Proposed date">
                {formatDate(request.proposed_date)}, {request.proposed_start_time}
                {request.proposed_end_time && `–${request.proposed_end_time}`}
              </Detail>
              <Detail label="Venue">{request.proposed_venue}</Detail>
              <Detail label="Expected participants">{request.expected_attendees.toLocaleString()}</Detail>
              <Detail label="Purpose and justification">
                <span className="whitespace-pre-line">{request.purpose}</span>
              </Detail>
            </dl>
          </Section>

          <Section title="Supporting documents">
            <Documents request={request} />
            {request.attachments.length > 0 && <p className="mt-2 text-xs text-ink-muted">Images open in a new tab. PDFs are downloaded, never opened in the browser.</p>}
          </Section>

          <Section title="Decisions and notes">
            <EventRequestTimeline
              entries={[...request.history].reverse().map((h) => ({
                key: h.history_id,
                decision: h.decision,
                status: h.new_status,
                remarks: h.remarks,
                updatedAt: h.updated_at,
                internal: !h.is_public,
                meta: [h.recorded_by, h.is_public ? 'Visible to submitter' : 'Internal'].join(' · '),
              }))}
            />
          </Section>
        </div>

        <div className="space-y-8">
          <Section title="Decision">
            <DecisionPanel key={request.latest_history_id} request={request} onChanged={onChanged} />
          </Section>

          {request.can_add_note && (
            <Section title="Internal notes">
              <InternalNoteForm eventRequestId={request.event_request_id} onAdded={onChanged} />
            </Section>
          )}

          <Section title="Organizer">
            <dl className="border-t border-line text-sm">
              <div className="border-b border-line py-3">
                <dt className="text-label text-ink-muted">Name or group</dt>
                <dd className="mt-0.5">{request.organizer.name}</dd>
              </div>
              <div className="border-b border-line py-3">
                <dt className="text-label text-ink-muted">Mobile number</dt>
                <dd className="mt-0.5 font-mono">{request.organizer.contact_number}</dd>
              </div>
              <div className="border-b border-line py-3">
                <dt className="text-label text-ink-muted">Email</dt>
                <dd className="mt-0.5 break-all">{request.organizer.contact_email ?? <span className="text-ink-muted">Not provided</span>}</dd>
              </div>
            </dl>
            <p className="mt-3 text-xs text-ink-muted">Personal information. Use only for evaluating this request.</p>
          </Section>

          <Section title="Same date">
            {request.same_date.length === 0 ? (
              <p className="text-sm text-ink-muted">No other suggestions are proposed for {formatDate(request.proposed_date)}.</p>
            ) : (
              <>
                <ul className="divide-y divide-line border-y border-line text-sm">
                  {request.same_date.map((other) => (
                    <li key={other.event_request_id} className="py-2.5">
                      <Link to={`/staff/event-requests/${other.event_request_id}`} className="font-medium">
                        {other.event_title}
                      </Link>
                      <p className="text-xs text-ink-muted">
                        {other.proposed_start_time} · {other.proposed_venue}
                        {other.barangay && ` · ${other.barangay}`} · {eventRequestStatusLabels[other.status]}
                      </p>
                    </li>
                  ))}
                </ul>
                <p className="mt-2 text-xs text-ink-muted">For information only. Other suggestions on the same date never decide this one.</p>
              </>
            )}
          </Section>
        </div>
      </div>
    </>
  )
}

export function EventRequestDetailPage() {
  const { eventRequestId } = useParams()
  const id = Number(eventRequestId)
  const { data, error, loading, reload } = useAsync(() => eventRequestService.show(id), [id])

  return (
    <div className="mx-auto max-w-6xl">
      <p className="mb-4 text-sm">
        <Link to="/staff/event-requests" className="font-medium">
          Back to event suggestions
        </Link>
      </p>

      {loading && !data && (
        <p className="flex items-center gap-2 text-sm text-ink-muted">
          <Spinner size="sm" className="text-brand" /> Loading event suggestion
        </p>
      )}

      {error && (
        <Alert tone={error.status === 403 || error.status === 404 ? 'warning' : 'danger'} title="This event suggestion could not be opened." className="max-w-2xl">
          <p>{error.status === 403 ? 'You do not have access to event suggestions.' : error.message}</p>
          <div className="mt-3 flex gap-2">
            {error.status !== 403 && error.status !== 404 && (
              <Button variant="secondary" size="sm" onClick={reload}>
                Try again
              </Button>
            )}
            <ButtonLink to="/staff/event-requests" variant="secondary" size="sm">
              Back to the list
            </ButtonLink>
          </div>
        </Alert>
      )}

      {data && !error && <EventRequestDetail request={data} onChanged={reload} />}
    </div>
  )
}
