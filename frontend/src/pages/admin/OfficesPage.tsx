import { useState } from 'react'
import { useForm } from 'react-hook-form'
import { zodResolver } from '@hookform/resolvers/zod'
import { z } from 'zod'
import { FormModal } from '../../components/admin/FormModal'
import { StatusBadge } from '../../components/admin/StatusBadge'
import { Button } from '../../components/common/Button'
import { PageHeader } from '../../components/common/PageHeader'
import { Alert } from '../../components/feedback/Alert'
import { ConfirmDialog } from '../../components/feedback/ConfirmDialog'
import { Field } from '../../components/forms/Field'
import { Input, Select, Textarea } from '../../components/forms/controls'
import { DataTable, type Column } from '../../components/tables/DataTable'
import { Pagination } from '../../components/tables/Pagination'
import { useAsync } from '../../hooks/useAsync'
import { useConfigList } from '../../hooks/useConfigList'
import { adminService } from '../../services/admin/adminService'
import { toApiError } from '../../services/api/client'
import { toast } from '../../store/toastStore'
import type { OfficeRecord } from '../../types/admin'
import { applyServerErrors } from '../../utils/formErrors'

const schema = z.object({
  office_name: z.string().trim().min(2, 'Enter the office name.').max(150),
  barangay_id: z.string(),
  description: z.string().trim().max(255),
})
type Values = z.infer<typeof schema>
const FIELDS = ['office_name', 'barangay_id', 'description'] as const

function OfficeForm({ office, onClose, onSaved }: { office: OfficeRecord | null; onClose: () => void; onSaved: () => void }) {
  const lookups = useAsync(adminService.lookups)
  const [formError, setFormError] = useState<string | null>(null)
  const { register, handleSubmit, setError, formState } = useForm<Values>({
    resolver: zodResolver(schema),
    defaultValues: {
      office_name: office?.office_name ?? '',
      barangay_id: office?.barangay ? String(office.barangay.barangay_id) : '',
      description: office?.description ?? '',
    },
  })

  async function save(values: Values) {
    setFormError(null)
    const body = { ...values, barangay_id: values.barangay_id === '' ? null : Number(values.barangay_id) }
    try {
      if (office) await adminService.updateOffice(office.office_id, body)
      else await adminService.createOffice(body)
      toast.success(office ? 'Office updated.' : 'Office added.')
      onSaved()
    } catch (error) {
      setFormError(applyServerErrors(error, FIELDS, setError))
    }
  }

  const barangays = lookups.data?.barangays.filter((b) => b.status === 'active' || b.barangay_id === office?.barangay?.barangay_id) ?? []

  return (
    <FormModal
      open
      title={office ? 'Edit office' : 'Add office'}
      submitLabel={office ? 'Save changes' : 'Add office'}
      submitting={formState.isSubmitting}
      error={formError}
      onSubmit={handleSubmit(save)}
      onClose={onClose}
    >
      <Field label="Office name" required error={formState.errors.office_name?.message} hint="Use the official name confirmed by the LGU.">
        {(p) => <Input {...p} {...register('office_name')} />}
      </Field>
      <Field label="Barangay" required error={formState.errors.barangay_id?.message} hint="Leave as municipal for a municipal office or operational group.">
        {(p) => (
          <Select {...p} {...register('barangay_id')}>
            <option value="">Municipal office (no barangay)</option>
            {barangays.map((b) => (
              <option key={b.barangay_id} value={b.barangay_id}>
                {b.barangay_name}
              </option>
            ))}
          </Select>
        )}
      </Field>
      <Field label="Description" error={formState.errors.description?.message}>
        {(p) => <Textarea {...p} {...register('description')} rows={3} maxLength={255} />}
      </Field>
    </FormModal>
  )
}

export function OfficesPage() {
  const lookups = useAsync(adminService.lookups)
  const list = useConfigList({ search: '', barangay: '', status: '' }, (params) => adminService.offices(params))
  const [editing, setEditing] = useState<OfficeRecord | 'new' | null>(null)
  const [toggling, setToggling] = useState<OfficeRecord | null>(null)
  const [busy, setBusy] = useState(false)

  async function toggleStatus() {
    if (!toggling) return
    setBusy(true)
    try {
      await adminService.updateOffice(toggling.office_id, { status: toggling.status === 'active' ? 'inactive' : 'active' })
      toast.success(toggling.status === 'active' ? 'Office deactivated.' : 'Office reactivated.')
      setToggling(null)
      list.reload()
    } catch (error) {
      toast.error(toApiError(error).message)
    } finally {
      setBusy(false)
    }
  }

  const columns: Column<OfficeRecord>[] = [
    {
      key: 'name',
      header: 'Office',
      render: (o) => (
        <>
          <p className="font-medium">{o.office_name}</p>
          {o.description && <p className="mt-0.5 text-xs text-ink-muted">{o.description}</p>}
        </>
      ),
    },
    { key: 'level', header: 'Level', render: (o) => (o.barangay ? `Barangay: ${o.barangay.barangay_name}` : 'Municipal') },
    { key: 'personnel', header: 'Active personnel', className: 'text-right', render: (o) => <span className="tabular-nums">{o.active_personnel_count}</span> },
    { key: 'routing', header: 'Active routes', className: 'text-right', render: (o) => <span className="tabular-nums">{o.active_routing_count}</span> },
    { key: 'status', header: 'Status', render: (o) => <StatusBadge status={o.status} /> },
    {
      key: 'actions',
      header: 'Actions',
      className: 'text-right whitespace-nowrap',
      render: (o) => (
        <div className="flex justify-end gap-1">
          <Button variant="ghost" size="sm" onClick={() => setEditing(o)} aria-label={`Edit ${o.office_name}`}>
            Edit
          </Button>
          <Button variant="ghost" size="sm" onClick={() => setToggling(o)} aria-label={`${o.status === 'active' ? 'Deactivate' : 'Activate'} ${o.office_name}`}>
            {o.status === 'active' ? 'Deactivate' : 'Activate'}
          </Button>
        </div>
      ),
    },
  ]

  return (
    <div className="mx-auto max-w-6xl">
      <PageHeader
        eyebrow="Configuration"
        title="Offices"
        description="Barangay offices and municipal offices or operational groups that receive routed concerns. Record only offices confirmed by the LGU."
        actions={<Button onClick={() => setEditing('new')}>Add office</Button>}
      />

      <form
        onSubmit={(e) => {
          e.preventDefault()
          list.apply()
        }}
        className="mt-6 grid gap-4 border border-line bg-surface p-4 sm:grid-cols-2 lg:grid-cols-[1.4fr_1fr_0.8fr_auto] lg:items-end"
        aria-label="Filter offices"
      >
        <Field label="Search" showOptional={false}>
          {(p) => <Input {...p} value={list.draft.search} onChange={(e) => list.setDraft({ ...list.draft, search: e.target.value })} placeholder="Office name" />}
        </Field>
        <Field label="Level" showOptional={false}>
          {(p) => (
            <Select {...p} value={list.draft.barangay} onChange={(e) => list.setDraft({ ...list.draft, barangay: e.target.value })}>
              <option value="">All offices</option>
              <option value="municipal">Municipal offices</option>
              {lookups.data?.barangays.map((b) => (
                <option key={b.barangay_id} value={b.barangay_id}>
                  Barangay: {b.barangay_name}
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
        <Alert tone="danger" title="The office list could not be loaded." className="mt-6">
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
            rowKey={(o) => o.office_id}
            loading={list.loading}
            emptyMessage={list.hasFilters ? 'No offices match these filters.' : 'No offices are recorded yet. Add the offices confirmed by the LGU.'}
          />
          <Pagination meta={list.data?.meta} onPage={list.setPage} />
        </div>
      )}

      {editing && (
        <OfficeForm
          office={editing === 'new' ? null : editing}
          onClose={() => setEditing(null)}
          onSaved={() => {
            setEditing(null)
            list.reload()
          }}
        />
      )}

      <ConfirmDialog
        open={toggling !== null}
        title={toggling?.status === 'active' ? 'Deactivate office' : 'Reactivate office'}
        confirmLabel={toggling?.status === 'active' ? 'Deactivate' : 'Reactivate'}
        destructive={toggling?.status === 'active'}
        loading={busy}
        onConfirm={() => void toggleStatus()}
        onCancel={() => setToggling(null)}
      >
        {toggling?.status === 'active' ? (
          <p>
            <strong>{toggling.office_name}</strong> will no longer be offered for new personnel links or routing rules, and its routing rules stop being used. Existing
            records are kept and the office can be reactivated later.
          </p>
        ) : (
          <p>
            <strong>{toggling?.office_name}</strong> will be available again for personnel and routing.
          </p>
        )}
      </ConfirmDialog>
    </div>
  )
}
