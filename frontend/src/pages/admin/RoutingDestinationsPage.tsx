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
import type { AdminLookups, RoutingPreviewItem, RoutingRule } from '../../types/admin'
import { applyServerErrors } from '../../utils/formErrors'

const schema = z.object({
  category_id: z.string().min(1, 'Select a concern category.'),
  office_id: z.string().min(1, 'Select the office that receives these concerns.'),
  barangay_id: z.string(),
  personnel_id: z.string(),
  notes: z.string().trim().max(255),
})
type Values = z.infer<typeof schema>
const FIELDS = ['category_id', 'office_id', 'barangay_id', 'personnel_id', 'notes'] as const

function RuleForm({ rule, lookups, onClose, onSaved }: { rule: RoutingRule | null; lookups: AdminLookups; onClose: () => void; onSaved: () => void }) {
  const [formError, setFormError] = useState<string | null>(null)
  const { register, handleSubmit, setError, setValue, control, formState } = useForm<Values>({
    resolver: zodResolver(schema),
    defaultValues: {
      category_id: rule ? String(rule.category.category_id) : '',
      office_id: rule ? String(rule.office.office_id) : '',
      barangay_id: rule?.barangay ? String(rule.barangay.barangay_id) : '',
      personnel_id: rule?.default_personnel ? String(rule.default_personnel.personnel_id) : '',
      notes: rule?.notes ?? '',
    },
  })

  const officeId = useWatch({ control, name: 'office_id' })
  const office = lookups.offices.find((o) => String(o.office_id) === officeId)
  // A barangay office only receives concerns from its own barangay.
  const fixedBarangay = office?.barangay_id ?? null
  const personnelOptions = lookups.personnel.filter((p) => String(p.office_id) === officeId && (p.status === 'active' || String(p.personnel_id) === String(rule?.default_personnel?.personnel_id)))

  async function save(values: Values) {
    setFormError(null)
    const body = {
      category_id: Number(values.category_id),
      office_id: Number(values.office_id),
      barangay_id: fixedBarangay ?? (values.barangay_id === '' ? null : Number(values.barangay_id)),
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

  return (
    <FormModal open title={rule ? 'Edit routing rule' : 'Add routing rule'} submitLabel={rule ? 'Save changes' : 'Add rule'} submitting={formState.isSubmitting} error={formError} onSubmit={handleSubmit(save)} onClose={onClose}>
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
      <Field label="Receiving office" required error={formState.errors.office_id?.message}>
        {(p) => (
          <Select
            {...p}
            {...register('office_id', {
              onChange: () => {
                setValue('personnel_id', '')
                setValue('barangay_id', '')
              },
            })}
          >
            <option value="">Select office</option>
            {lookups.offices
              .filter((o) => keepIfCurrent(o.status, o.office_id, rule?.office.office_id))
              .map((o) => (
                <option key={o.office_id} value={o.office_id}>
                  {o.office_name}
                  {o.barangay_name ? ` (${o.barangay_name})` : ' (Municipal)'}
                </option>
              ))}
          </Select>
        )}
      </Field>
      {fixedBarangay !== null ? (
        <div className="text-sm">
          <p className="text-label text-ink">Applies to</p>
          <p className="mt-1">Barangay {office?.barangay_name} only</p>
          <p className="mt-1 text-[13px] text-ink-muted">A barangay office only receives concerns from its own barangay.</p>
          {formState.errors.barangay_id?.message && <p className="mt-1 text-[13px] text-danger">{formState.errors.barangay_id.message}</p>}
        </div>
      ) : (
        <Field label="Applies to" required error={formState.errors.barangay_id?.message} hint="A rule for one barangay takes priority over a rule for every barangay.">
          {(p) => (
            <Select {...p} {...register('barangay_id')}>
              <option value="">Every barangay</option>
              {lookups.barangays
                .filter((b) => keepIfCurrent(b.status, b.barangay_id, rule?.barangay?.barangay_id))
                .map((b) => (
                  <option key={b.barangay_id} value={b.barangay_id}>
                    Only {b.barangay_name}
                  </option>
                ))}
            </Select>
          )}
        </Field>
      )}
      <Field label="Default personnel" error={formState.errors.personnel_id?.message} hint={officeId ? 'Active personnel of the selected office.' : 'Select an office first.'}>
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
  const [barangayId, setBarangayId] = useState('')
  const [preview, setPreview] = useState<RoutingPreviewItem[] | null>(null)
  const [checking, setChecking] = useState(false)

  async function check() {
    if (!categoryId) return
    setChecking(true)
    try {
      setPreview(await adminService.routingPreview(Number(categoryId), barangayId ? Number(barangayId) : undefined))
    } catch (error) {
      toast.error(toApiError(error).message)
    } finally {
      setChecking(false)
    }
  }

  const uncovered = coverage.data?.filter((c) => c.category_status === 'active' && !c.covered) ?? []

  return (
    <div className="mt-8 grid gap-8 lg:grid-cols-2">
      <section aria-labelledby="coverage-heading">
        <h2 id="coverage-heading" className="text-heading">
          Coverage by category
        </h2>
        <p className="mt-1 text-sm text-ink-muted">Counts only usable rules: active, with an active category and office.</p>
        {uncovered.length > 0 && (
          <Alert tone="warning" className="mt-3">
            {uncovered.length} active {uncovered.length === 1 ? 'category has' : 'categories have'} no usable route yet.
          </Alert>
        )}
        <div className="mt-3 overflow-x-auto border border-line bg-surface">
          <table className="w-full text-left text-sm">
            <thead>
              <tr className="border-b border-line bg-subtle">
                <th scope="col" className="text-label px-4 py-2.5 text-ink-muted">Category</th>
                <th scope="col" className="text-label px-4 py-2.5 text-right text-ink-muted">Every barangay</th>
                <th scope="col" className="text-label px-4 py-2.5 text-right text-ink-muted">One barangay</th>
                <th scope="col" className="text-label px-4 py-2.5 text-ink-muted">Coverage</th>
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
              {coverage.data?.map((c) => (
                <tr key={c.category_id} className="border-b border-line last:border-b-0">
                  <td className="px-4 py-2.5">
                    {c.category_name}
                    {c.category_status !== 'active' && <span className="ml-2 text-xs text-ink-muted">(inactive)</span>}
                  </td>
                  <td className="px-4 py-2.5 text-right tabular-nums">{c.all_barangay_rules}</td>
                  <td className="px-4 py-2.5 text-right tabular-nums">{c.barangay_specific_rules}</td>
                  <td className="px-4 py-2.5">{c.covered ? <Badge tone="success">Routed</Badge> : <Badge tone="warning">No route</Badge>}</td>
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
        <p className="mt-1 text-sm text-ink-muted">See which offices a concern would be routed to. This does not change any record.</p>
        <div className="mt-3 grid gap-3 border border-line bg-surface p-4 sm:grid-cols-[1fr_1fr_auto] sm:items-end">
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
          <Field label="Barangay" showOptional={false}>
            {(p) => (
              <Select {...p} value={barangayId} onChange={(e) => setBarangayId(e.target.value)}>
                <option value="">No specific barangay (municipality-wide rules only)</option>
                {lookups.barangays.map((b) => (
                  <option key={b.barangay_id} value={b.barangay_id}>
                    {b.barangay_name}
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
          <div className="mt-3">
            {preview.length === 0 ? (
              <p className="text-sm text-ink-muted">No usable route. A concern like this could not be routed until a rule is added.</p>
            ) : (
              <ol className="divide-y divide-line border border-line bg-surface text-sm">
                {preview.map((item, i) => (
                  <li key={item.routing_id} className="flex gap-3 px-4 py-2.5">
                    <span className="font-semibold text-brand tabular-nums">{i + 1}</span>
                    <div>
                      <p className="font-medium">{item.office.office_name}</p>
                      <p className="text-xs text-ink-muted">
                        {item.scope === 'barangay' ? 'Barangay-specific rule' : 'Rule for every barangay'}
                        {item.default_personnel && ` · Default: ${item.default_personnel.full_name}`}
                      </p>
                    </div>
                  </li>
                ))}
              </ol>
            )}
          </div>
        )}
      </section>
    </div>
  )
}

export function RoutingDestinationsPage() {
  const lookups = useAsync(adminService.lookups)
  const list = useConfigList({ category_id: '', office_id: '', barangay: '', status: '' }, (params) => adminService.routing(params))
  const [editing, setEditing] = useState<RoutingRule | 'new' | null>(null)
  const [toggling, setToggling] = useState<RoutingRule | null>(null)
  const [busy, setBusy] = useState(false)
  const [version, setVersion] = useState(0)

  function refresh() {
    list.reload()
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

  const columns: Column<RoutingRule>[] = [
    { key: 'category', header: 'Category', render: (r) => r.category.category_name },
    {
      key: 'office',
      header: 'Receiving office',
      render: (r) => (
        <>
          <p>{r.office.office_name}</p>
          {r.office.status !== 'active' && <p className="text-xs text-warning">Office inactive</p>}
        </>
      ),
    },
    { key: 'scope', header: 'Applies to', render: (r) => (r.barangay ? `Only ${r.barangay.barangay_name}` : 'Every barangay') },
    {
      key: 'personnel',
      header: 'Default personnel',
      render: (r) =>
        r.default_personnel ? (
          <span className={r.default_personnel.usable ? '' : 'text-ink-muted line-through'}>{r.default_personnel.full_name}</span>
        ) : (
          <span className="text-ink-muted">None</span>
        ),
    },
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
          <Button variant="ghost" size="sm" onClick={() => setEditing(r)} aria-label={`Edit ${r.category.category_name} to ${r.office.office_name} routing rule}`}>
            Edit
          </Button>
          <Button variant="ghost" size="sm" onClick={() => setToggling(r)} aria-label={`${r.status === 'active' ? 'Deactivate' : 'Activate'} ${r.category.category_name} to ${r.office.office_name} routing rule}`}>
            {r.status === 'active' ? 'Deactivate' : 'Activate'}
          </Button>
        </div>
      ),
    },
  ]

  return (
    <div className="mx-auto max-w-6xl">
      <PageHeader
        eyebrow="Configuration"
        title="Routing destinations"
        description="Which office receives each concern category. Routing rules must be confirmed with the LGU. AI-assisted recommendations will only choose from usable rules."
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
        className="mt-3 grid gap-4 border border-line bg-surface p-4 sm:grid-cols-2 lg:grid-cols-[1fr_1fr_1fr_0.7fr_auto] lg:items-end"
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
        <Field label="Applies to" showOptional={false}>
          {(p) => (
            <Select {...p} value={list.draft.barangay} onChange={(e) => list.setDraft({ ...list.draft, barangay: e.target.value })}>
              <option value="">Any scope</option>
              <option value="all">Every barangay</option>
              {lookups.data?.barangays.map((b) => (
                <option key={b.barangay_id} value={b.barangay_id}>
                  Only {b.barangay_name}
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
          {list.hasFilters && (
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
            emptyMessage={list.hasFilters ? 'No routing rules match these filters.' : 'No routing rules yet. Add offices first, then route each category to an office.'}
          />
          <Pagination meta={list.data?.meta} onPage={list.setPage} />
        </div>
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
          {toggling?.category.category_name} → {toggling?.office.office_name} ({toggling?.barangay ? `only ${toggling.barangay.barangay_name}` : 'every barangay'})
          {toggling?.status === 'active' ? ' will stop being used for routing. The rule is kept and can be reactivated.' : ' will be used for routing again.'}
        </p>
      </ConfirmDialog>
    </div>
  )
}
