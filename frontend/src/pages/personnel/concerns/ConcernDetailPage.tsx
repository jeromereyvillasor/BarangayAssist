import type { ReactNode } from 'react'
import { Link, useParams } from 'react-router-dom'
import { Badge } from '../../../components/common/Badge'
import { Button, ButtonLink } from '../../../components/common/Button'
import { Spinner } from '../../../components/common/Spinner'
import { AiRecommendationPanel } from '../../../components/concerns/AiRecommendationPanel'
import { ReviewDecisionForm } from '../../../components/concerns/ReviewDecisionForm'
import { StatusUpdateForm } from '../../../components/concerns/StatusUpdateForm'
import { ConcernProgress, StatusTimeline } from '../../../components/common/StatusTimeline'
import { Alert } from '../../../components/feedback/Alert'
import { useAsync } from '../../../hooks/useAsync'
import { concernService } from '../../../services/concerns/concernService'
import { useAuthStore } from '../../../store/authStore'
import type { StaffConcernDetail } from '../../../types/concern'
import { formatDateTime, formatFileSize } from '../../../utils/format'
import { concernStatusLabels, concernStatusTones } from '../../../utils/labels'

const ROUTING_TITLES = {
  missing: 'Not routed: no routing rule',
  ambiguous: 'Not routed: more than one routing rule',
  not_routed: 'Not routed yet',
} as const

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

function ConcernDetail({ concern, onChanged }: { concern: StaffConcernDetail; onChanged: () => void }) {
  const photo = concern.attachments[0]
  const isAdministrator = useAuthStore((s) => s.user?.role.role_key === 'administrator')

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
          {(concern.permissions.can_start_work || concern.permissions.can_resolve) && (
            <Section title="Progress">
              <StatusUpdateForm key={concern.status} concern={concern} onSaved={onChanged} onReload={onChanged} />
            </Section>
          )}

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
            <AiRecommendationPanel concern={concern} />

            <h3 className="mt-6 text-sm font-semibold">Final decision</h3>
            <p className="mt-1 text-xs text-ink-muted">Confirmed by authorized personnel. Kept separate from the AI suggestion above.</p>
            <dl className="mt-3 border-t border-line">
              <Detail label="Category">{concern.category ?? <span className="text-ink-muted">Not yet classified</span>}</Detail>
              <Detail label={concern.assignment ? 'Office' : 'Routed to'}>
                {concern.assignment?.office ??
                  concern.office ??
                  (concern.routing && concern.routing.status !== 'routed' ? (
                    <span className="text-warning">Not routed</span>
                  ) : (
                    <span className="text-ink-muted">Not yet routed (confirm the category first)</span>
                  ))}
              </Detail>
              {concern.assignment && (
                <Detail label="Assigned personnel">
                  {concern.assignment.personnel}
                  {concern.assignment.position && <span className="text-ink-muted"> · {concern.assignment.position}</span>}
                  <span className="mt-0.5 block text-xs text-ink-muted">
                    Assigned {formatDateTime(concern.assignment.assigned_at)} by {concern.assignment.confirmed_by}
                  </span>
                </Detail>
              )}
              {concern.classified_at && (
                <Detail label="Confirmed by">
                  {concern.classified_by} · {formatDateTime(concern.classified_at)}
                  {concern.ai_recommendation?.review_outcome && (
                    <Badge tone={concern.ai_recommendation.review_outcome === 'confirmed' ? 'success' : 'warning'} className="ml-2 align-middle">
                      {concern.ai_recommendation.review_outcome === 'confirmed' ? 'Matches AI suggestion' : 'Changed from AI suggestion'}
                    </Badge>
                  )}
                </Detail>
              )}
              {concern.classification_remarks && <Detail label="Reviewer remarks">{concern.classification_remarks}</Detail>}
            </dl>

            {concern.routing && concern.routing.status !== 'routed' && concern.assignment === null && (
              <Alert tone={concern.routing.status === 'ambiguous' ? 'danger' : 'warning'} title={ROUTING_TITLES[concern.routing.status]} className="mt-4">
                {concern.routing.message && <p>{concern.routing.message}</p>}
                {concern.routing.status !== 'not_routed' && <p className="mt-1">The concern stays For Review and cannot be assigned until the routing configuration is fixed.</p>}
                {isAdministrator && concern.routing.status !== 'not_routed' && (
                  <Link to="/staff/admin/routing" className="mt-1 inline-block font-medium">
                    Open Routing destinations
                  </Link>
                )}
              </Alert>
            )}

            {concern.permissions.can_review && (
              <div className="mt-6 border-t border-line pt-5">
                <h3 className="text-sm font-semibold">{concern.classified_at ? 'Revise or assign' : 'Review and decide'}</h3>
                <p className="mt-1 mb-4 text-sm text-ink-muted">
                  Confirm or change the AI suggestion. The AI does not assign concerns; nothing is saved until you confirm.
                </p>
                <ReviewDecisionForm
                  key={`${concern.classified_at ?? 'new'}-${concern.ai_recommendation?.ai_id ?? 'none'}`}
                  concern={concern}
isAdministrator={isAdministrator} onSaved={onChanged} onReload={onChanged} />
              </div>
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

      {data && <ConcernDetail concern={data} onChanged={reload} />}
    </div>
  )
}
