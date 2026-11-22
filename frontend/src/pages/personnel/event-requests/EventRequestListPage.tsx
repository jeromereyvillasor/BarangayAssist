import { useState, type FormEvent } from 'react'
import { useNavigate, useSearchParams } from 'react-router-dom'
import { Badge } from '../../../components/common/Badge'
import { Button } from '../../../components/common/Button'
import { PageHeader } from '../../../components/common/PageHeader'
import { Alert } from '../../../components/feedback/Alert'
import { Field } from '../../../components/forms/Field'
import { Input, Select } from '../../../components/forms/controls'
import { DataTable, type Column } from '../../../components/tables/DataTable'
import { Pagination } from '../../../components/tables/Pagination'
import { useAsync } from '../../../hooks/useAsync'
import { staffService } from '../../../services/api/staff'
import { eventRequestService } from '../../../services/eventRequests/eventRequestService'
import type { StaffEventRequestFilters, StaffEventRequestListItem } from '../../../types/eventRequest'
import type { EventRequestStatus } from '../../../types/staff'
import { formatDate, formatDateTime } from '../../../utils/format'
import { eventRequestDecisionLabels, eventRequestStatusLabels, eventRequestStatusTones } from '../../../utils/labels'

const FILTER_KEYS = ['search', 'status', 'barangay_id', 'date_from', 'date_to', 'awaiting_decision'] as const

const columns: Column<StaffEventRequestListItem>[] = [
  { key: 'ref', header: 'Reference No.', render: (r) => <span className="font-mono text-[13px] font-medium whitespace-nowrap">{r.reference_no}</span> },
  {
    key: 'event',
    header: 'Event or activity',
    className: 'min-w-[16rem]',
    render: (r) => (
      <>
        <p className="text-ink">{r.event_title}</p>
        <p className="mt-0.5 text-xs text-ink-muted">
          {r.event_type}
          {r.document_count > 0 && ` · ${r.document_count} ${r.document_count === 1 ? 'document' : 'documents'}`}
        </p>
      </>
    ),
  },
  { key: 'organizer', header: 'Organizer', render: (r) => r.organizer_name },
  { key: 'barangay', header: 'Barangay', render: (r) => r.barangay ?? '—' },
  {
    key: 'date',
    header: 'Proposed date',
    render: (r) => (
      <span className="whitespace-nowrap">
        {formatDate(r.proposed_date)}
        <span className="block text-xs text-ink-muted">{r.proposed_start_time}</span>
      </span>
    ),
  },
  { key: 'status', header: 'Status', render: (r) => <Badge tone={eventRequestStatusTones[r.status]}>{eventRequestStatusLabels[r.status]}</Badge> },
  {
    key: 'decision',
    header: 'Last decision',
    render: (r) =>
      r.last_decision ? (
        <span className="text-sm">
          {eventRequestDecisionLabels[r.last_decision.decision]}
          <span className="block text-xs text-ink-muted">{formatDateTime(r.last_decision.updated_at)}</span>
        </span>
      ) : (
        '—'
      ),
  },
]

export function EventRequestListPage() {
  const navigate = useNavigate()
  const [params, setParams] = useSearchParams()
  // Includes inactive barangays, so requests from a barangay deactivated later stay filterable.
  const barangays = useAsync(staffService.barangays)

  const filters: StaffEventRequestFilters = {
    search: params.get('search') ?? '',
    status: (params.get('status') ?? '') as EventRequestStatus | '',
    barangay_id: params.get('barangay_id') ?? '',
    date_from: params.get('date_from') ?? '',
    date_to: params.get('date_to') ?? '',
    awaiting_decision: params.get('awaiting_decision') ?? '',
    page: Number(params.get('page') ?? '1') || 1,
  }
  const query = params.toString()
  const { data, error, loading, reload } = useAsync(() => eventRequestService.list(filters), [query])

  // Draft filter values; applied to the URL on submit so the list is shareable and survives reloads.
  const [draft, setDraft] = useState(() => Object.fromEntries(FILTER_KEYS.map((k) => [k, params.get(k) ?? ''])) as Record<(typeof FILTER_KEYS)[number], string>)

  function apply(e: FormEvent) {
    e.preventDefault()
    const next = new URLSearchParams()
    for (const key of FILTER_KEYS) if (draft[key].trim()) next.set(key, draft[key].trim())
    setParams(next)
  }

  function clearFilters() {
    setDraft({ search: '', status: '', barangay_id: '', date_from: '', date_to: '', awaiting_decision: '' })
    setParams(new URLSearchParams())
  }

  function goToPage(page: number) {
    const next = new URLSearchParams(params)
    next.set('page', String(page))
    setParams(next)
  }

  const hasFilters = FILTER_KEYS.some((k) => params.get(k))

  return (
    <div className="mx-auto max-w-6xl">
      <PageHeader
        eyebrow="Event Suggestions"
        title="Barangay event suggestions"
        description="Requests from residents and organizers, newest first. Every decision is recorded by authorized personnel; none is automatic."
      />

      <form onSubmit={apply} className="mt-6 grid gap-4 border border-line bg-surface p-4 sm:grid-cols-2 lg:grid-cols-[1.4fr_1fr_1fr_0.9fr_0.9fr_auto] lg:items-end" aria-label="Filter event suggestions">
        <Field label="Reference or title" showOptional={false}>
          {(p) => <Input {...p} value={draft.search} onChange={(e) => setDraft({ ...draft, search: e.target.value })} placeholder="e.g. BA-E-2026 or clean-up" />}
        </Field>
        <Field label="Status" showOptional={false}>
          {(p) => (
            <Select {...p} value={draft.status} onChange={(e) => setDraft({ ...draft, status: e.target.value })}>
              <option value="">All statuses</option>
              {(Object.keys(eventRequestStatusLabels) as EventRequestStatus[]).map((s) => (
                <option key={s} value={s}>
                  {eventRequestStatusLabels[s]}
                </option>
              ))}
            </Select>
          )}
        </Field>
        <Field label="Barangay" showOptional={false}>
          {(p) => (
            <Select {...p} value={draft.barangay_id} onChange={(e) => setDraft({ ...draft, barangay_id: e.target.value })}>
              <option value="">All barangays</option>
              {barangays.data?.map((b) => (
                <option key={b.barangay_id} value={b.barangay_id}>
                  {b.barangay_name}
                  {b.status === 'inactive' ? ' (inactive)' : ''}
                </option>
              ))}
            </Select>
          )}
        </Field>
        <Field label="Event from" showOptional={false}>
          {(p) => <Input {...p} type="date" value={draft.date_from} onChange={(e) => setDraft({ ...draft, date_from: e.target.value })} />}
        </Field>
        <Field label="Event to" showOptional={false}>
          {(p) => <Input {...p} type="date" value={draft.date_to} onChange={(e) => setDraft({ ...draft, date_to: e.target.value })} />}
        </Field>
        <label className="flex items-center gap-2 text-sm sm:col-span-2 lg:order-last lg:col-span-6">
          <input
            type="checkbox"
            className="size-4 accent-brand"
            checked={draft.awaiting_decision === '1'}
            onChange={(e) => setDraft({ ...draft, awaiting_decision: e.target.checked ? '1' : '' })}
          />
          Only suggestions awaiting a decision (Submitted, For Review, or For Revision)
        </label>
        <div className="flex gap-2">
          <Button type="submit">Apply</Button>
          {hasFilters && (
            <Button variant="ghost" onClick={clearFilters}>
              Clear
            </Button>
          )}
        </div>
      </form>

      {error && (
        <Alert tone="danger" title="The event suggestion list could not be loaded." className="mt-6">
          <p>{error.message}</p>
          <Button variant="secondary" size="sm" className="mt-3" onClick={reload}>
            Try again
          </Button>
        </Alert>
      )}

      {!error && (
        <div className="mt-6">
          <DataTable
            columns={columns}
            rows={data?.data ?? []}
            rowKey={(r) => r.event_request_id}
            loading={loading}
            onRowClick={(r) => navigate(`/staff/event-requests/${r.event_request_id}`)}
            emptyMessage={hasFilters ? 'No event suggestions match these filters.' : 'No event suggestions have been submitted yet.'}
          />
          <div className="mt-4">
            <Pagination meta={data?.meta} onPage={goToPage} />
          </div>
        </div>
      )}
    </div>
  )
}
