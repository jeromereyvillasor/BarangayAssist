import type { ReactNode } from 'react'
import { Link, useParams } from 'react-router-dom'
import { Badge } from '../../../components/common/Badge'
import { Button, ButtonLink } from '../../../components/common/Button'
import { Spinner } from '../../../components/common/Spinner'
import { ConcernProgress, StatusTimeline } from '../../../components/common/StatusTimeline'
import { Alert } from '../../../components/feedback/Alert'
import { useAsync } from '../../../hooks/useAsync'
import { concernService } from '../../../services/concerns/concernService'
import type { StaffConcernDetail } from '../../../types/concern'
import { formatDateTime, formatFileSize } from '../../../utils/format'
import { concernStatusLabels, concernStatusTones } from '../../../utils/labels'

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

function ConcernDetail({ concern }: { concern: StaffConcernDetail }) {
  const photo = concern.attachments[0]

  return (
    <>
      <div className="flex flex-col gap-3 border-b border-line pb-6 sm:flex-row sm:items-end sm:justify-between">
        <div>
          <p className="text-eyebrow text-brand">Citizen concern</p>
          <h1 className="mt-1 font-mono text-2xl font-semibold tracking-wide break-all">{concern.reference_no}</h1>
          <p className="mt-1 text-sm text-ink-muted">Submitted {formatDateTime(concern.submitted_at)}</p>
        </div>
        <Badge tone={concernStatusTones[concern.status]} className="self-start sm:self-auto">
          {concernStatusLabels[concern.status]}
        </Badge>
      </div>

      <div className="py-6">
        <ConcernProgress status={concern.status} />
      </div>

      <div className="grid gap-10 lg:grid-cols-[minmax(0,1fr)_20rem]">
        <div className="space-y-8">
          <Section title="Concern">
            <dl className="border-t border-line">
              <Detail label="Barangay">{concern.barangay.barangay_name ?? '—'}</Detail>
              <Detail label="Location">{concern.location}</Detail>
              <Detail label="Description">
                <span className="whitespace-pre-line">{concern.description}</span>
              </Detail>
            </dl>
          </Section>

          <Section title="Supporting photo">
            {photo ? (
              <figure>
                <a href={photo.url} target="_blank" rel="noopener noreferrer" className="block max-w-xl border border-line bg-subtle">
                  <img src={photo.url} alt={`Supporting photo for concern ${concern.reference_no}`} className="max-h-[28rem] w-full object-contain" />
                </a>
                <figcaption className="mt-2 text-xs text-ink-muted">
                  {photo.original_name} · {formatFileSize(photo.file_size)} · Opens in a new tab
                </figcaption>
              </figure>
            ) : (
              <p className="text-sm text-ink-muted">No photo was attached.</p>
            )}
          </Section>

          <Section title="Classification and routing">
            <dl className="border-t border-line">
              <Detail label="Category">{concern.category ?? <span className="text-ink-muted">Not yet classified</span>}</Detail>
              <Detail label="Office">{concern.office ?? <span className="text-ink-muted">Not yet routed</span>}</Detail>
            </dl>
            {!concern.category && (
              <p className="mt-3 text-sm text-ink-muted">
                AI-assisted classification and the routing review are not available yet. They will be reviewed and confirmed by authorized personnel.
              </p>
            )}
          </Section>
        </div>

        <div className="space-y-8">
          <Section title="Submitted by">
            <dl className="border-t border-line text-sm">
              <div className="border-b border-line py-3">
                <dt className="text-label text-ink-muted">Name</dt>
                <dd className="mt-0.5">{concern.submitter.name}</dd>
              </div>
              <div className="border-b border-line py-3">
                <dt className="text-label text-ink-muted">Mobile number</dt>
                <dd className="mt-0.5 font-mono">{concern.submitter.contact_number}</dd>
              </div>
              <div className="border-b border-line py-3">
                <dt className="text-label text-ink-muted">Email</dt>
                <dd className="mt-0.5 break-all">{concern.submitter.contact_email ?? <span className="text-ink-muted">Not provided</span>}</dd>
              </div>
            </dl>
            <p className="mt-3 text-xs text-ink-muted">Personal information. Use only for handling this concern.</p>
          </Section>

          <Section title="Status history">
            <StatusTimeline
              entries={[...concern.history].reverse().map((h) => ({
                key: h.history_id,
                status: h.new_status,
                remarks: h.remarks,
                updatedAt: h.updated_at,
                isResolution: h.is_resolution,
                meta: [h.updated_by ?? 'System', h.is_public ? 'Visible to resident' : 'Internal'].join(' · '),
              }))}
            />
          </Section>
        </div>
      </div>
    </>
  )
}

export function ConcernDetailPage() {
  const { concernId } = useParams()
  const id = Number(concernId)
  const { data, error, loading, reload } = useAsync(() => concernService.show(id), [id])

  return (
    <div className="mx-auto max-w-6xl">
      <p className="mb-4 text-sm">
        <Link to="/staff/concerns" className="font-medium">
          Back to citizen concerns
        </Link>
      </p>

      {loading && (
        <p className="flex items-center gap-2 text-sm text-ink-muted">
          <Spinner size="sm" className="text-brand" /> Loading concern
        </p>
      )}

      {error && (
        <Alert tone={error.status === 403 || error.status === 404 ? 'warning' : 'danger'} title="This concern could not be opened." className="max-w-2xl">
          <p>{error.status === 403 ? 'You do not have access to this concern.' : error.message}</p>
          <div className="mt-3 flex gap-2">
            {error.status !== 403 && error.status !== 404 && (
              <Button variant="secondary" size="sm" onClick={reload}>
                Try again
              </Button>
            )}
            <ButtonLink to="/staff/concerns" variant="secondary" size="sm">
              Back to the list
            </ButtonLink>
          </div>
        </Alert>
      )}

      {data && <ConcernDetail concern={data} />}
    </div>
  )
}
