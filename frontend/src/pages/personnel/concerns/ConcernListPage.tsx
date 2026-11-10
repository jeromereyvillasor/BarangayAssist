import { useState, type FormEvent } from 'react'
import { useNavigate, useSearchParams } from 'react-router-dom'
import { Badge } from '../../../components/common/Badge'
import { Button } from '../../../components/common/Button'
import { PageHeader } from '../../../components/common/PageHeader'
import { Alert } from '../../../components/feedback/Alert'
import { Field } from '../../../components/forms/Field'
import { Input, Select } from '../../../components/forms/controls'
import { DataTable, type Column } from '../../../components/tables/DataTable'
import { useAsync } from '../../../hooks/useAsync'
import { staffService } from '../../../services/api/staff'
import { concernService } from '../../../services/concerns/concernService'
import { useAuthStore } from '../../../store/authStore'
import type { StaffConcernFilters, StaffConcernListItem } from '../../../types/concern'
import type { ConcernStatus } from '../../../types/staff'
import { formatDateTime } from '../../../utils/format'
import { concernStatusLabels, concernStatusTones } from '../../../utils/labels'

const FILTER_KEYS = ['status', 'barangay_id', 'search', 'date_from', 'date_to', 'awaiting_review'] as const
type FilterKey = (typeof FILTER_KEYS)[number]

// Older bookmarked URLs used "from" and "to" for the submission date; still read them.
const LEGACY_KEYS: Partial<Record<FilterKey, string>> = { date_from: 'from', date_to: 'to' }

const columns: Column<StaffConcernListItem>[] = [
  { key: 'ref', header: 'Reference No.', render: (c) => <span className="font-mono text-[13px] font-medium whitespace-nowrap">{c.reference_no}</span> },
  { key: 'submitted', header: 'Submitted', render: (c) => <span className="whitespace-nowrap">{formatDateTime(c.submitted_at)}</span> },
  { key: 'barangay', header: 'Barangay', render: (c) => c.barangay ?? '—' },
  {
    key: 'concern',
    header: 'Concern',
    className: 'min-w-[16rem]',
    render: (c) => (
      <>
        <p className="text-ink">{c.description_excerpt}</p>
        <p className="mt-0.5 text-xs text-ink-muted">
          {c.location}
          {c.has_attachment && ' · Photo attached'}
        </p>
      </>
    ),
  },
  {
    key: 'ai',
    header: 'AI suggestion',
    render: (c) =>
      c.ai_status === 'suggested' ? (
        <span className="text-ink-muted">{c.ai_category}</span>
      ) : (
        <span className="text-xs text-ink-muted">{c.ai_status === 'none' ? 'Not analysed' : 'No suggestion'}</span>
      ),
  },
  {
    key: 'confirmed',
    header: 'Confirmed',
    render: (c) =>
      c.confirmed ? (
        <>
          <p className="text-ink">{c.category}</p>
          {c.office && <p className="mt-0.5 text-xs text-ink-muted">{c.office}</p>}
        </>
      ) : (
        <span className="text-ink-muted">Not yet</span>
      ),
  },
  { key: 'status', header: 'Status', render: (c) => <Badge tone={concernStatusTones[c.status]}>{concernStatusLabels[c.status]}</Badge> },
]

export function ConcernListPage() {
  const navigate = useNavigate()
  const [params, setParams] = useSearchParams()
  const assignedOnly = useAuthStore((s) => s.user?.role.role_key === 'assigned_personnel')
  // Includes inactive barangays, so concerns submitted before a barangay was deactivated stay filterable.
  const barangays = useAsync(staffService.barangays)

  const read = (key: FilterKey): string => {
    const legacy = LEGACY_KEYS[key]
    return params.get(key) ?? (legacy ? params.get(legacy) : null) ?? ''
  }

  const filters: StaffConcernFilters = {
    status: read('status') as ConcernStatus | '',
    barangay_id: read('barangay_id'),
    search: read('search'),
    date_from: read('date_from'),
    date_to: read('date_to'),
    awaiting_review: read('awaiting_review'),
    page: Number(params.get('page') ?? '1') || 1,
  }
  const query = params.toString()
  const { data, error, loading, reload } = useAsync(() => concernService.list(filters), [query])

  // Draft filter values; applied to the URL on submit so the list is shareable and survives reloads.
  const [draft, setDraft] = useState(() => Object.fromEntries(FILTER_KEYS.map((k) => [k, read(k)])) as Record<FilterKey, string>)

  function apply(e: FormEvent) {
    e.preventDefault()
    const next = new URLSearchParams()
    for (const key of FILTER_KEYS) if (draft[key].trim()) next.set(key, draft[key].trim())
    setParams(next)
  }

  function clearFilters() {
    setDraft({ status: '', barangay_id: '', search: '', date_from: '', date_to: '', awaiting_review: '' })
    setParams(new URLSearchParams())
  }

  function goToPage(page: number) {
    const next = new URLSearchParams(params)
    next.set('page', String(page))
    setParams(next)
  }

  const hasFilters = FILTER_KEYS.some((k) => read(k))
  const meta = data?.meta

  return (
    <div className="mx-auto max-w-6xl">
      <PageHeader
        eyebrow="Citizen Concerns"
        title={assignedOnly ? 'Concerns assigned to you' : 'Citizen concerns'}
        description={
          assignedOnly
            ? 'Concerns assigned to you, newest first.'
            : 'Submitted concerns, newest first. AI suggestions are advisory; authorized personnel confirm each classification and assignment.'
        }
      />

      <form onSubmit={apply} className="mt-6 grid gap-4 border border-line bg-surface p-4 sm:grid-cols-2 lg:grid-cols-[1.2fr_1fr_1fr_0.8fr_0.8fr_auto] lg:items-end" aria-label="Filter concerns">
        <Field label="Reference number" showOptional={false}>
          {(p) => <Input {...p} value={draft.search} onChange={(e) => setDraft({ ...draft, search: e.target.value })} placeholder="e.g. 7K4MQ9XD" className="font-mono placeholder:font-sans" />}
        </Field>
        <Field label="Status" showOptional={false}>
          {(p) => (
            <Select {...p} value={draft.status} onChange={(e) => setDraft({ ...draft, status: e.target.value })}>
              <option value="">All statuses</option>
              {(Object.keys(concernStatusLabels) as ConcernStatus[]).map((s) => (
                <option key={s} value={s}>
                  {concernStatusLabels[s]}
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
        <Field label="From" showOptional={false}>
          {(p) => <Input {...p} type="date" value={draft.date_from} onChange={(e) => setDraft({ ...draft, date_from: e.target.value })} />}
        </Field>
        <Field label="To" showOptional={false}>
          {(p) => <Input {...p} type="date" value={draft.date_to} onChange={(e) => setDraft({ ...draft, date_to: e.target.value })} />}
        </Field>
        {!assignedOnly && (
          <label className="flex items-center gap-2 text-sm sm:col-span-2 lg:order-last lg:col-span-6">
            <input
              type="checkbox"
              className="size-4 accent-brand"
              checked={draft.awaiting_review === '1'}
              onChange={(e) => setDraft({ ...draft, awaiting_review: e.target.checked ? '1' : '' })}
            />
            Only concerns awaiting review (Submitted or For Review)
          </label>
        )}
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
        <Alert tone="danger" title="The concern list could not be loaded." className="mt-6">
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
            rowKey={(c) => c.concern_id}
            loading={loading}
            onRowClick={(c) => navigate(`/staff/concerns/${c.concern_id}`)}
            emptyMessage={
              hasFilters
                ? 'No concerns match these filters.'
                : assignedOnly
                  ? 'No concerns are assigned to you.'
                  : 'No citizen concerns have been submitted yet.'
            }
          />

          {meta && meta.total > 0 && (
            <div className="mt-4 flex flex-col gap-3 text-sm sm:flex-row sm:items-center sm:justify-between">
              <p className="text-ink-muted">
                Showing {meta.from}–{meta.to} of {meta.total}
              </p>
              {meta.last_page > 1 && (
                <div className="flex items-center gap-2">
                  <Button variant="secondary" size="sm" disabled={meta.current_page <= 1} onClick={() => goToPage(meta.current_page - 1)}>
                    Previous
                  </Button>
                  <span className="px-2 text-ink-muted">
                    Page {meta.current_page} of {meta.last_page}
                  </span>
                  <Button variant="secondary" size="sm" disabled={meta.current_page >= meta.last_page} onClick={() => goToPage(meta.current_page + 1)}>
                    Next
                  </Button>
                </div>
              )}
            </div>
          )}
        </div>
      )}
    </div>
  )
}
