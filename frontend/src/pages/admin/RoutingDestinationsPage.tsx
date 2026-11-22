import { useState } from 'react'
import { useForm, useWatch } from 'react-hook-form'
import { zodResolver } from '@hookform/resolvers/zod'
import { z } from 'zod'
import { FormModal } from '../../components/admin/FormModal'
import { StatusBadge } from '../../components/admin/StatusBadge'
import { Badge } from '../../components/common/Badge'
import { Button } from '../../components/common/Button'
import { PageHeader } from '../../components/common/PageHeader'
import { Spinner } from '../../components/common/Spinner'
import { Alert } from '../../components/feedback/Alert'
import { ConfirmDialog } from '../../components/feedback/ConfirmDialog'
import { Field } from '../../components/forms/Field'
import { Select, Textarea } from '../../components/forms/controls'
import { DataTable, type Column } from '../../components/tables/DataTable'
import { Pagination } from '../../components/tables/Pagination'
import { useAsync } from '../../hooks/useAsync'
import { useConfigList } from '../../hooks/useConfigList'
import { adminService } from '../../services/admin/adminService'
import { toApiError } from '../../services/api/client'
import { toast } from '../../store/toastStore'
import type { AdminLookups, RoutingPreviewItem, RoutingRule, RoutingStatus } from '../../types/admin'
import { applyServerErrors } from '../../utils/formErrors'

const schema = z.object({
  category_id: z.string().min(1, 'Select a concern category.'),
  office_id: z.string().min(1, 'Select the municipal office that receives these concerns.'),
  personnel_id: z.string(),
  notes: z.string().trim().max(255),
})
type Values = z.infer<typeof schema>
const FIELDS = ['category_id', 'office_id', 'personnel_id', 'notes'] as const

const ROUTING_BADGE: Record<RoutingStatus, { tone: 'success' | 'warning' | 'danger'; label: string }> = {
  routed: { tone: 'success', label: 'Routed' },
  missing: { tone: 'warning', label: 'No route' },
  ambiguous: { tone: 'danger', label: 'Ambiguous' },
}

/**
 * Add or edit a municipality-wide rule (category → municipal office). Legacy
 * barangay-specific rules open a notes-only form: they are kept for review but
 * never used for routing. The server enforces every rule again.
 */
function RuleForm({ rule, lookups, onClose, onSaved }: { rule: RoutingRule | null; lookups: AdminLookups; onClose: () => void; onSaved: () => void }) {
  const [formError, setFormError] = useState<string | null>(null)
  const legacy = rule?.legacy ?? false
  const { register, handleSubmit, setError, setValue, control, formState } = useForm<Values>({
    resolver: zodResolver(schema),
    defaultValues: {
      category_id: rule ? String(rule.category.category_id) : '',
      office_id: rule ? String(rule.office.office_id) : '',
      personnel_id: rule?.default_personnel ? String(rule.default_personnel.personnel_id) : '',
      notes: rule?.notes ?? '',
    },
  })

  const officeId = useWatch({ control, name: 'office_id' })
  const personnelOptions = lookups.personnel.filter((p) => String(p.office_id) === officeId && (p.status === 'active' || String(p.personnel_id) === String(rule?.default_personnel?.personnel_id)))

  async function save(values: Values) {
    setFormError(null)
    const body = legacy
      ? { notes: values.notes }
      : {
          category_id: Number(values.category_id),
          office_id: Number(values.office_id),
          personnel_id: values.personnel_id === '' ? null : Number(values.personnel_id),
          notes: values.notes,
        }
    try {
      if (rule) await adminService.updateRouting(rule.routing_id, body)
      else await adminService.createRouting(body)
      toast.success(rule ? 'Routing rule updated.' : 'Routing rule added.')
      onSaved()
    } catch (error) {
      setFormError(applyServerErrors(error, FIELDS, setError))
    }
  }

  const keepIfCurrent = (status: string, id: number, currentId: number | undefined) => status === 'active' || id === currentId

  if (legacy && rule) {
    return (
      <FormModal open title="Legacy barangay rule" submitLabel="Save notes" submitting={formState.isSubmitting} error={formError} onSubmit={handleSubmit(save)} onClose={onClose}>
        <Alert tone="warning" title="Not used for routing">
          This rule only applies to Barangay {rule.barangay?.barangay_name}. Concerns are routed by municipality-wide rules only, so this rule is kept for review but never used.
          It can only be deactivated or have its notes edited.
        </Alert>
        <dl className="space-y-2 text-sm">
          <div>
            <dt className="text-label text-ink-muted">Category</dt>
            <dd>{rule.category.category_name}</dd>
          </div>
          <div>
            <dt className="text-label text-ink-muted">Office</dt>
            <dd>
              {rule.office.office_name}
              {rule.office.barangay_name && <span className="text-ink-muted"> ({rule.office.barangay_name})</span>}
            </dd>
          </div>
        </dl>
        <Field label="Notes" error={formState.errors.notes?.message} hint="For example, what should replace this rule.">
          {(p) => <Textarea {...p} {...register('notes')} rows={3} maxLength={255} />}
        </Field>
      </FormModal>
    )
  }

  return (
    <FormModal open title={rule ? 'Edit routing rule' : 'Add routing rule'} submitLabel={rule ? 'Save changes' : 'Add rule'} submitting={formState.isSubmitting} error={formError} onSubmit={handleSubmit(save)} onClose={onClose}>
      <p className="text-sm text-ink-muted">
        The rule applies to every barangay. Each category can have only one active rule, and only municipal offices can receive concerns.
      </p>
      <Field label="Concern category" required error={formState.errors.category_id?.message}>
        {(p) => (
          <Select {...p} {...register('category_id')}>
            <option value="">Select category</option>
            {lookups.categories
              .filter((c) => keepIfCurrent(c.status, c.category_id, rule?.category.category_id))
              .map((c) => (
                <option key={c.category_id} value={c.category_id}>
                  {c.category_name}
                </option>
              ))}
          </Select>
        )}
      </Field>
      <Field label="Receiving municipal office" required error={formState.errors.office_id?.message} hint="Barangay offices are not listed: they cannot receive routed concerns.">
        {(p) => (
          <Select {...p} {...register('office_id', { onChange: () => setValue('personnel_id', '') })}>
            <option value="">Select office</option>
            {lookups.offices
              .filter((o) => o.barangay_id === null && keepIfCurrent(o.status, o.office_id, rule?.office.office_id))
              .map((o) => (
                <option key={o.office_id} value={o.office_id}>
                  {o.office_name}
                </option>
              ))}
          </Select>
        )}
      </Field>
      <Field label="Default personnel" error={formState.errors.personnel_id?.message} hint={officeId ? 'Only a suggestion for the reviewer; it never assigns anyone by itself.' : 'Select an office first.'}>
        {(p) => (
          <Select {...p} {...register('personnel_id')} disabled={!officeId}>
            <option value="">No default personnel</option>
            {personnelOptions.map((person) => (
              <option key={person.personnel_id} value={person.personnel_id}>
                {person.full_name} — {person.position}
              </option>
            ))}
          </Select>
        )}
      </Field>
      <Field label="Notes" error={formState.errors.notes?.message}>
        {(p) => <Textarea {...p} {...register('notes')} rows={2} maxLength={255} />}
      </Field>
    </FormModal>
  )
}

function CoverageAndPreview({ lookups }: { lookups: AdminLookups }) {
  const coverage = useAsync(adminService.routingCoverage)
  const [categoryId, setCategoryId] = useState('')
  const [preview, setPreview] = useState<RoutingPreviewItem[] | null>(null)
  const [checking, setChecking] = useState(false)

  async function check() {
    if (!categoryId) return
    setChecking(true)
    try {
      setPreview(await adminService.routingPreview(Number(categoryId)))
    } catch (error) {
      toast.error(toApiError(error).message)
    } finally {
      setChecking(false)
    }
  }

  const active = coverage.data?.filter((c) => c.category_status === 'active') ?? []
  const missing = active.filter((c) => c.routing_status === 'missing')
  const ambiguous = active.filter((c) => c.routing_status === 'ambiguous')
  const unstaffed = active.filter((c) => c.routing_status === 'routed' && c.assignable_personnel === 0)

  return (
    <div className="mt-8 grid gap-8 lg:grid-cols-2">
      <section aria-labelledby="coverage-heading">
        <h2 id="coverage-heading" className="text-heading">
          Routing by category
        </h2>
        <p className="mt-1 text-sm text-ink-muted">
          A confirmed category is routed to the single active municipality-wide rule&apos;s office. With no rule, or more than one, the concern cannot be assigned.
        </p>
        {missing.length > 0 && (
          <Alert tone="warning" className="mt-3">
            {missing.length} active {missing.length === 1 ? 'category has' : 'categories have'} no route: {missing.map((c) => c.category_name).join(', ')}. Add a rule for each.
          </Alert>
        )}
        {ambiguous.length > 0 && (
          <Alert tone="danger" className="mt-3">
            {ambiguous.map((c) => c.category_name).join(', ')} {ambiguous.length === 1 ? 'has' : 'have'} more than one active rule. The system does not choose between them; deactivate all but one.
          </Alert>
        )}
        {unstaffed.length > 0 && (
          <Alert tone="info" className="mt-3">
            {unstaffed.map((c) => c.category_name).join(', ')}: the routed office has no personnel who can be assigned yet.
          </Alert>
        )}
        <div className="mt-3 overflow-x-auto border border-line bg-surface">
          <table className="w-full text-left text-sm">
            <thead>
              <tr className="border-b border-line bg-subtle">
                <th scope="col" className="text-label px-4 py-2.5 text-ink-muted">Category</th>
                <th scope="col" className="text-label px-4 py-2.5 text-ink-muted">Routed to</th>
                <th scope="col" className="text-label px-4 py-2.5 text-right text-ink-muted">Assignable</th>
                <th scope="col" className="text-label px-4 py-2.5 text-ink-muted">Status</th>
              </tr>
            </thead>
            <tbody>
              {coverage.loading && (
                <tr>
                  <td colSpan={4} className="px-4 py-6 text-center text-ink-muted">
                    <Spinner size="sm" className="mr-2 align-middle text-brand" /> Loading
                  </td>
                </tr>
              )}
              {coverage.error && (
                <tr>
                  <td colSpan={4} className="px-4 py-6 text-center text-danger">
                    The routing summary could not be loaded. {coverage.error.message}
                  </td>
                </tr>
              )}
              {coverage.data?.map((c) => (
                <tr key={c.category_id} className="border-b border-line last:border-b-0">
                  <td className="px-4 py-2.5">
                    {c.category_name}
                    {c.category_status !== 'active' && <span className="ml-2 text-xs text-ink-muted">(inactive)</span>}
                    {c.legacy_barangay_rules > 0 && <span className="mt-0.5 block text-xs text-warning">{c.legacy_barangay_rules} legacy barangay rule(s) to review</span>}
                  </td>
                  <td className="px-4 py-2.5">{c.offices.length === 0 ? <span className="text-ink-muted">—</span> : c.offices.map((o) => o.office_name).join(', ')}</td>
                  <td className="px-4 py-2.5 text-right tabular-nums">{c.assignable_personnel ?? '—'}</td>
                  <td className="px-4 py-2.5">
                    <Badge tone={ROUTING_BADGE[c.routing_status].tone}>{ROUTING_BADGE[c.routing_status].label}</Badge>
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      </section>

      <section aria-labelledby="preview-heading">
        <h2 id="preview-heading" className="text-heading">
          Check routing
        </h2>
        <p className="mt-1 text-sm text-ink-muted">See where a concern of this category would be routed. Routing is the same for every barangay. This does not change any record.</p>
        <div className="mt-3 grid gap-3 border border-line bg-surface p-4 sm:grid-cols-[1fr_auto] sm:items-end">
          <Field label="Category" showOptional={false}>
            {(p) => (
              <Select {...p} value={categoryId} onChange={(e) => setCategoryId(e.target.value)}>
                <option value="">Select category</option>
                {lookups.categories.map((c) => (
                  <option key={c.category_id} value={c.category_id}>
                    {c.category_name}
                  </option>
                ))}
              </Select>
            )}
          </Field>
          <Button variant="secondary" onClick={() => void check()} loading={checking} disabled={!categoryId}>
            Check
          </Button>
        </div>
        {preview && (
          <div className="mt-3" aria-live="polite">
            {preview.length === 0 && (
              <Alert tone="warning" title="No route">
                No active municipality-wide rule sends this category to an active municipal office. Concerns of this category cannot be assigned until a rule is added.
              </Alert>
            )}
            {preview.length === 1 && (
              <div className="border border-line bg-surface px-4 py-3 text-sm">
                <p className="text-label text-ink-muted">Routed to</p>
                <p className="mt-0.5 font-medium">{preview[0].office.office_name}</p>
                <p className="text-xs text-ink-muted">
                  Every barangay
                  {preview[0].default_personnel && ` · Suggested personnel: ${preview[0].default_personnel.full_name}`}
                </p>
              </div>
            )}
            {preview.length > 1 && (
              <Alert tone="danger" title="Ambiguous: not routed">
                More than one active rule applies ({preview.map((item) => item.office.office_name).join(', ')}). The system does not choose between them, so concerns of this category cannot be assigned until only one rule is active.
              </Alert>
            )}
          </div>
        )}
      </section>
    </div>
  )
}

export function RoutingDestinationsPage() {
  const lookups = useAsync(adminService.lookups)
  // Municipality-wide rules; legacy barangay-specific rules are listed separately for review.
  const list = useConfigList({ category_id: '', office_id: '', status: '', barangay: 'all' }, (params) => adminService.routing(params))
  const legacy = useConfigList({ barangay: 'legacy' }, (params) => adminService.routing(params))
  const [editing, setEditing] = useState<RoutingRule | 'new' | null>(null)
  const [toggling, setToggling] = useState<RoutingRule | null>(null)
  const [busy, setBusy] = useState(false)
  const [version, setVersion] = useState(0)

  function refresh() {
    list.reload()
    legacy.reload()
    lookups.reload()
    setVersion((v) => v + 1)
  }

  async function toggleStatus() {
    if (!toggling) return
    setBusy(true)
    try {
      await adminService.updateRouting(toggling.routing_id, { status: toggling.status === 'active' ? 'inactive' : 'active' })
      toast.success(toggling.status === 'active' ? 'Routing rule deactivated.' : 'Routing rule reactivated.')
      setToggling(null)
      refresh()
    } catch (error) {
      toast.error(toApiError(error).message)
    } finally {
      setBusy(false)
    }
  }

  const office = (r: RoutingRule) => (
    <>
      <p>{r.office.office_name}</p>
      {r.office.barangay_name && <p className="text-xs text-ink-muted">Barangay office ({r.office.barangay_name})</p>}
      {r.office.status !== 'active' && <p className="text-xs text-warning">Office inactive</p>}
    </>
  )
  const personnel = (r: RoutingRule) =>
    r.default_personnel ? (
      <span className={r.default_personnel.usable ? '' : 'text-ink-muted line-through'}>{r.default_personnel.full_name}</span>
    ) : (
      <span className="text-ink-muted">None</span>
    )
  const label = (r: RoutingRule) => `${r.category.category_name} to ${r.office.office_name} routing rule`

  const columns: Column<RoutingRule>[] = [
    { key: 'category', header: 'Category', render: (r) => r.category.category_name },
    { key: 'office', header: 'Receiving office', render: office },
    { key: 'personnel', header: 'Suggested personnel', render: personnel },
    {
      key: 'status',
      header: 'Status',
      render: (r) => (
        <div className="flex flex-wrap gap-1">
          <StatusBadge status={r.status} />
          {r.status === 'active' && !r.usable && <Badge tone="warning">Not used</Badge>}
        </div>
      ),
    },
    {
      key: 'actions',
      header: 'Actions',
      className: 'text-right whitespace-nowrap',
      render: (r) => (
        <div className="flex justify-end gap-1">
          <Button variant="ghost" size="sm" onClick={() => setEditing(r)} aria-label={`Edit ${label(r)}`}>
            Edit
          </Button>
          <Button variant="ghost" size="sm" onClick={() => setToggling(r)} aria-label={`${r.status === 'active' ? 'Deactivate' : 'Activate'} ${label(r)}`}>
            {r.status === 'active' ? 'Deactivate' : 'Activate'}
          </Button>
        </div>
      ),
    },
  ]

  const legacyColumns: Column<RoutingRule>[] = [
    { key: 'category', header: 'Category', render: (r) => r.category.category_name },
    { key: 'scope', header: 'Only for', render: (r) => `Barangay ${r.barangay?.barangay_name ?? ''}` },
    { key: 'office', header: 'Office', render: office },
    { key: 'status', header: 'Status', render: (r) => <StatusBadge status={r.status} /> },
    { key: 'notes', header: 'Notes', render: (r) => r.notes ?? <span className="text-ink-muted">—</span> },
    {
      key: 'actions',
      header: 'Actions',
      className: 'text-right whitespace-nowrap',
      render: (r) => (
        <div className="flex justify-end gap-1">
          <Button variant="ghost" size="sm" onClick={() => setEditing(r)} aria-label={`Edit notes of legacy ${label(r)}`}>
            Notes
          </Button>
          {r.status === 'active' && (
            <Button variant="ghost" size="sm" onClick={() => setToggling(r)} aria-label={`Deactivate legacy ${label(r)}`}>
              Deactivate
            </Button>
          )}
        </div>
      ),
    },
  ]

  const legacyCount = legacy.data?.meta?.total ?? 0

  return (
    <div className="mx-auto max-w-6xl">
      <PageHeader
        eyebrow="Configuration"
        title="Routing destinations"
        description="Which municipal office receives each concern category, for every barangay. After authorized personnel confirm a concern's category, it is routed automatically by these rules. Office names and rules must be confirmed with the LGU."
        actions={
          <Button onClick={() => setEditing('new')} disabled={!lookups.data}>
            Add routing rule
          </Button>
        }
      />

      {lookups.data && <CoverageAndPreview key={version} lookups={lookups.data} />}

      <h2 className="text-heading mt-10">Routing rules</h2>
      <form
        onSubmit={(e) => {
          e.preventDefault()
          list.apply()
        }}
        className="mt-3 grid gap-4 border border-line bg-surface p-4 sm:grid-cols-2 lg:grid-cols-[1fr_1fr_0.7fr_auto] lg:items-end"
        aria-label="Filter routing rules"
      >
        <Field label="Category" showOptional={false}>
          {(p) => (
            <Select {...p} value={list.draft.category_id} onChange={(e) => list.setDraft({ ...list.draft, category_id: e.target.value })}>
              <option value="">All categories</option>
              {lookups.data?.categories.map((c) => (
                <option key={c.category_id} value={c.category_id}>
                  {c.category_name}
                </option>
              ))}
            </Select>
          )}
        </Field>
        <Field label="Office" showOptional={false}>
          {(p) => (
            <Select {...p} value={list.draft.office_id} onChange={(e) => list.setDraft({ ...list.draft, office_id: e.target.value })}>
              <option value="">All offices</option>
              {lookups.data?.offices.map((o) => (
                <option key={o.office_id} value={o.office_id}>
                  {o.office_name}
                </option>
              ))}
            </Select>
          )}
        </Field>
        <Field label="Status" showOptional={false}>
          {(p) => (
            <Select {...p} value={list.draft.status} onChange={(e) => list.setDraft({ ...list.draft, status: e.target.value })}>
              <option value="">All</option>
              <option value="active">Active</option>
              <option value="inactive">Inactive</option>
            </Select>
          )}
        </Field>
        <div className="flex gap-2">
          <Button type="submit">Apply</Button>
          {(list.draft.category_id || list.draft.office_id || list.draft.status) && (
            <Button variant="ghost" onClick={list.clear}>
              Clear
            </Button>
          )}
        </div>
      </form>

      {list.error ? (
        <Alert tone="danger" title="The routing rules could not be loaded." className="mt-6">
          <p>{list.error.message}</p>
          <Button variant="secondary" size="sm" className="mt-3" onClick={list.reload}>
            Try again
          </Button>
        </Alert>
      ) : (
        <div className="mt-6">
          <DataTable
            columns={columns}
            rows={list.data?.data ?? []}
            rowKey={(r) => r.routing_id}
            loading={list.loading}
            emptyMessage="No routing rules yet. Add municipal offices first, then route each category to one office."
          />
          <Pagination meta={list.data?.meta} onPage={list.setPage} />
        </div>
      )}

      {(legacyCount > 0 || legacy.error) && (
        <section aria-labelledby="legacy-heading" className="mt-10">
          <h2 id="legacy-heading" className="text-heading">
            Review needed: legacy barangay rules
          </h2>
          <Alert tone="warning" className="mt-3">
            These rules were made for a single barangay before routing became municipality-wide. They are kept so they can be reviewed, but they are never used to route concerns,
            and barangay offices cannot receive routed concerns. They can be deactivated or annotated; they cannot be reactivated or changed. Nothing is deleted.
          </Alert>
          {legacy.error ? (
            <Alert tone="danger" title="The legacy rules could not be loaded." className="mt-3">
              <p>{legacy.error.message}</p>
            </Alert>
          ) : (
            <div className="mt-3">
              <DataTable columns={legacyColumns} rows={legacy.data?.data ?? []} rowKey={(r) => r.routing_id} loading={legacy.loading} emptyMessage="No legacy rules." />
              <Pagination meta={legacy.data?.meta} onPage={legacy.setPage} />
            </div>
          )}
        </section>
      )}

      {editing && lookups.data && (
        <RuleForm
          rule={editing === 'new' ? null : editing}
          lookups={lookups.data}
          onClose={() => setEditing(null)}
          onSaved={() => {
            setEditing(null)
            refresh()
          }}
        />
      )}

      <ConfirmDialog
        open={toggling !== null}
        title={toggling?.status === 'active' ? 'Deactivate routing rule' : 'Reactivate routing rule'}
        confirmLabel={toggling?.status === 'active' ? 'Deactivate' : 'Reactivate'}
        destructive={toggling?.status === 'active'}
        loading={busy}
        onConfirm={() => void toggleStatus()}
        onCancel={() => setToggling(null)}
      >
        <p>
          {toggling?.category.category_name} → {toggling?.office.office_name}
          {toggling?.legacy && ` (legacy rule for Barangay ${toggling.barangay?.barangay_name})`}
          {toggling?.status === 'active'
            ? toggling.legacy
              ? ' will be marked inactive. It is already not used for routing, and it cannot be reactivated.'
              : ' will stop routing this category. Until another rule is active, these concerns cannot be assigned. The rule is kept and can be reactivated.'
            : ' will route this category again. Each category can have only one active rule.'}
        </p>
      </ConfirmDialog>
    </div>
  )
}
