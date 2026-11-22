import type { ReactNode } from 'react'
import { Link } from 'react-router-dom'
import { Button } from '../../components/common/Button'
import { PageHeader } from '../../components/common/PageHeader'
import { Spinner } from '../../components/common/Spinner'
import { Alert } from '../../components/feedback/Alert'
import { useAsync } from '../../hooks/useAsync'
import { staffService } from '../../services/api/staff'
import { useAuthStore } from '../../store/authStore'
import type { StaffOverview, StatusCounts } from '../../types/staff'
import { concernStatusLabels, eventRequestStatusLabels, roleLabels } from '../../utils/labels'

function Section({ title, description, children }: { title: string; description?: string; children: ReactNode }) {
  return (
    <section className="border-b border-line py-8 last:border-b-0">
      <h2 className="text-heading">{title}</h2>
      {description && <p className="mt-1 max-w-2xl text-sm text-ink-muted">{description}</p>}
      <div className="mt-5">{children}</div>
    </section>
  )
}

/** One bordered strip of status counts — a single row on desktop, a 2-column grid on phones. */
function StatusStrip<S extends string>({ counts, labels }: { counts: StatusCounts<S>; labels: Record<S, string> }) {
  const entries = Object.keys(labels) as S[]
  return (
    <dl className="grid grid-cols-2 border-t border-l border-line bg-surface sm:grid-cols-3 lg:grid-cols-6">
      <div className="border-r border-b border-line px-4 py-3">
        <dt className="text-label text-ink-muted">Total</dt>
        <dd className="mt-1 text-2xl font-semibold tabular-nums">{counts.total}</dd>
      </div>
      {entries.map((status) => (
        <div key={status} className="border-r border-b border-line px-4 py-3">
          <dt className="text-label text-ink-muted">{labels[status]}</dt>
          <dd className="mt-1 text-2xl font-semibold tabular-nums">{counts.by_status[status]}</dd>
        </div>
      ))}
    </dl>
  )
}

function EmptyNote({ children }: { children: ReactNode }) {
  return <p className="mt-3 text-sm text-ink-muted">{children}</p>
}

function ConfigurationSection({ configuration, aiConfigured }: { configuration: NonNullable<StaffOverview['configuration']>; aiConfigured: boolean }) {
  const rows: Array<[string, number, string, string]> = [
    ['Barangays', configuration.barangays, 'Active barangays residents can select', '/staff/admin/barangays'],
    ['Concern categories', configuration.categories, 'Categories available for classification', '/staff/admin/categories'],
    ['Offices', configuration.offices, 'Barangay offices and operational groups', '/staff/admin/offices'],
    ['Personnel', configuration.personnel, 'Staff linked to an office', '/staff/admin/personnel'],
    ['Routing destinations', configuration.routing_destinations, 'Category-to-office routing rules', '/staff/admin/routing'],
    ['Active staff accounts', configuration.staff_accounts, 'Accounts that can sign in', '/staff/admin/accounts'],
  ]
  const routingNotReady = configuration.offices === 0 || configuration.personnel === 0 || configuration.routing_destinations === 0

  return (
    <Section title="Configuration readiness" description="Records the system needs before concerns can be routed and assigned.">
      {routingNotReady && (
        <Alert tone="warning" title="Routing is not configured yet" className="mb-5 max-w-3xl">
          Concerns cannot be routed or assigned until offices, personnel, and routing destinations are recorded. Enter only records confirmed by
          the LGU, using the Configuration pages.
        </Alert>
      )}
      <div className="overflow-x-auto border border-line bg-surface">
        <table className="w-full text-left text-sm">
          <thead>
            <tr className="border-b border-line bg-subtle">
              <th scope="col" className="text-label px-4 py-2.5 text-ink-muted">Record</th>
              <th scope="col" className="text-label px-4 py-2.5 text-right text-ink-muted">Count</th>
              <th scope="col" className="text-label hidden px-4 py-2.5 text-ink-muted sm:table-cell">Purpose</th>
            </tr>
          </thead>
          <tbody>
            {rows.map(([label, count, purpose, href]) => (
              <tr key={label} className="border-b border-line last:border-b-0">
                <td className="px-4 py-2.5 font-medium">
                  <Link to={href}>{label}</Link>
                </td>
                <td className={`px-4 py-2.5 text-right tabular-nums ${count === 0 ? 'font-semibold text-warning' : ''}`}>{count}</td>
                <td className="hidden px-4 py-2.5 text-ink-muted sm:table-cell">{purpose}</td>
              </tr>
            ))}
          </tbody>
        </table>
      </div>
      <p className="mt-4 max-w-3xl text-sm">
        <span className="font-medium">AI service: </span>
        {aiConfigured ? (
          'configured.'
        ) : (
          <span className="text-ink-muted">
            not configured. Concerns are not analysed automatically; authorized personnel classify them manually. External AI processing needs
            LGU and Data Protection Officer approval first.
          </span>
        )}
      </p>
    </Section>
  )
}

export function DashboardPage() {
  const user = useAuthStore((s) => s.user)
  const { data, error, loading, reload } = useAsync(staffService.overview)

  const assignedOnly = data?.scope === 'assigned'
  const awaitingReview = data ? data.concerns.by_status.submitted + data.concerns.by_status.for_review : 0
  const eventCounts = data?.event_requests?.by_status
  const eventsAwaiting = eventCounts ? eventCounts.submitted + eventCounts.for_review + eventCounts.for_revision : 0

  return (
    <div className="mx-auto max-w-6xl">
      <PageHeader
        eyebrow={user ? roleLabels[user.role.role_key] : undefined}
        title="Dashboard"
        description={
          assignedOnly
            ? 'Concerns assigned to you and their current status.'
            : 'Current counts of citizen concerns and barangay event suggestions across the municipality.'
        }
      />

      {loading && (
        <p className="mt-8 flex items-center gap-2 text-sm text-ink-muted">
          <Spinner size="sm" className="text-brand" /> Loading dashboard
        </p>
      )}

      {error && (
        <Alert tone="danger" title="The dashboard could not be loaded." className="mt-8 max-w-2xl">
          <p>{error.message}</p>
          <Button variant="secondary" size="sm" className="mt-3" onClick={reload}>
            Try again
          </Button>
        </Alert>
      )}

      {data && (
        <>
          <Section
            title={assignedOnly ? 'Concerns assigned to you' : 'Citizen concerns'}
            description="Counts by status. AI suggestions are advisory; every assignment is confirmed by authorized personnel."
          >
            <StatusStrip counts={data.concerns} labels={concernStatusLabels} />
            {data.concerns.total === 0 ? (
              <EmptyNote>{assignedOnly ? 'No concerns are assigned to you.' : 'No citizen concerns have been submitted yet.'}</EmptyNote>
            ) : (
              <p className="mt-4 flex flex-wrap gap-x-6 gap-y-2 text-sm">
                {!assignedOnly && awaitingReview > 0 && (
                  <Link to="/staff/concerns?awaiting_review=1" className="font-medium">
                    Review {awaitingReview} {awaitingReview === 1 ? 'concern' : 'concerns'} awaiting a decision
                  </Link>
                )}
                <Link to="/staff/concerns" className="font-medium">
                  View {assignedOnly ? 'your assigned' : 'all'} concerns
                </Link>
              </p>
            )}
          </Section>

          {data.event_requests && (
            <Section title="Barangay event suggestions" description="Counts by status. Every decision is recorded by authorized personnel.">
              <StatusStrip counts={data.event_requests} labels={eventRequestStatusLabels} />
              {data.event_requests.total === 0 ? (
                <EmptyNote>No event suggestions have been submitted yet.</EmptyNote>
              ) : (
                <p className="mt-4 flex flex-wrap gap-x-6 gap-y-2 text-sm">
                  {eventsAwaiting > 0 && (
                    <Link to="/staff/event-requests?awaiting_decision=1" className="font-medium">
                      Review {eventsAwaiting} event {eventsAwaiting === 1 ? 'suggestion' : 'suggestions'} awaiting a decision
                    </Link>
                  )}
                  <Link to="/staff/event-requests" className="font-medium">
                    View all event suggestions
                  </Link>
                </p>
              )}
            </Section>
          )}

          {data.configuration && <ConfigurationSection configuration={data.configuration} aiConfigured={data.ai_service_configured === true} />}
        </>
      )}
    </div>
  )
}
