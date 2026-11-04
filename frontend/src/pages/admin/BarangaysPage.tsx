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
import { Input, Select } from '../../components/forms/controls'
import { DataTable, type Column } from '../../components/tables/DataTable'
import { useConfigList } from '../../hooks/useConfigList'
import { adminService } from '../../services/admin/adminService'
import { toApiError } from '../../services/api/client'
import { toast } from '../../store/toastStore'
import type { BarangayRecord } from '../../types/admin'
import { applyServerErrors } from '../../utils/formErrors'

const schema = z.object({ barangay_name: z.string().trim().min(2, 'Enter the barangay name.').max(120) })
type Values = z.infer<typeof schema>

function BarangayForm({ barangay, onClose, onSaved }: { barangay: BarangayRecord | null; onClose: () => void; onSaved: () => void }) {
  const [formError, setFormError] = useState<string | null>(null)
  const { register, handleSubmit, setError, formState } = useForm<Values>({
    resolver: zodResolver(schema),
    defaultValues: { barangay_name: barangay?.barangay_name ?? '' },
  })

  async function save(values: Values) {
    setFormError(null)
    try {
      if (barangay) await adminService.updateBarangay(barangay.barangay_id, values)
      else await adminService.createBarangay(values)
      toast.success(barangay ? 'Barangay updated.' : 'Barangay added.')
      onSaved()
    } catch (error) {
      setFormError(applyServerErrors(error, ['barangay_name'], setError))
    }
  }

  return (
    <FormModal open title={barangay ? 'Edit barangay' : 'Add barangay'} submitLabel={barangay ? 'Save changes' : 'Add barangay'} submitting={formState.isSubmitting} error={formError} onSubmit={handleSubmit(save)} onClose={onClose}>
      <Field label="Barangay name" required error={formState.errors.barangay_name?.message} hint="Use the official name from the LGU or PSA list.">
        {(p) => <Input {...p} {...register('barangay_name')} />}
      </Field>
    </FormModal>
  )
}

export function BarangaysPage() {
  const list = useConfigList({ search: '', status: '' }, (params) => adminService.barangays(params))
  const [editing, setEditing] = useState<BarangayRecord | 'new' | null>(null)
  const [toggling, setToggling] = useState<BarangayRecord | null>(null)
  const [busy, setBusy] = useState(false)

  async function toggleStatus() {
    if (!toggling) return
    setBusy(true)
    try {
      await adminService.updateBarangay(toggling.barangay_id, { status: toggling.status === 'active' ? 'inactive' : 'active' })
      toast.success(toggling.status === 'active' ? 'Barangay deactivated.' : 'Barangay reactivated.')
      setToggling(null)
      list.reload()
    } catch (error) {
      toast.error(toApiError(error).message)
    } finally {
      setBusy(false)
    }
  }

  const columns: Column<BarangayRecord>[] = [
    { key: 'name', header: 'Barangay', render: (b) => <span className="font-medium">{b.barangay_name}</span> },
    { key: 'offices', header: 'Offices', className: 'text-right', render: (b) => <span className="tabular-nums">{b.office_count}</span> },
    { key: 'concerns', header: 'Concerns', className: 'text-right', render: (b) => <span className="tabular-nums">{b.concern_count}</span> },
    { key: 'status', header: 'Status', render: (b) => <StatusBadge status={b.status} /> },
    {
      key: 'actions',
      header: 'Actions',
      className: 'text-right whitespace-nowrap',
      render: (b) => (
        <div className="flex justify-end gap-1">
          <Button variant="ghost" size="sm" onClick={() => setEditing(b)} aria-label={`Edit ${b.barangay_name}`}>
            Edit
          </Button>
          <Button variant="ghost" size="sm" onClick={() => setToggling(b)} aria-label={`${b.status === 'active' ? 'Deactivate' : 'Activate'} ${b.barangay_name}`}>
            {b.status === 'active' ? 'Deactivate' : 'Activate'}
          </Button>
        </div>
      ),
    },
  ]

  return (
    <div className="mx-auto max-w-6xl">
      <PageHeader
        eyebrow="Configuration"
        title="Barangays"
        description="Barangays residents can select. The initial list of 36 must be verified against the official LGU or PSA list."
        actions={<Button onClick={() => setEditing('new')}>Add barangay</Button>}
      />

      <form
        onSubmit={(e) => {
          e.preventDefault()
          list.apply()
        }}
        className="mt-6 grid gap-4 border border-line bg-surface p-4 sm:grid-cols-[1.4fr_0.8fr_auto] sm:items-end"
        aria-label="Filter barangays"
      >
        <Field label="Search" showOptional={false}>
          {(p) => <Input {...p} value={list.draft.search} onChange={(e) => list.setDraft({ ...list.draft, search: e.target.value })} placeholder="Barangay name" />}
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
        <Alert tone="danger" title="The barangays could not be loaded." className="mt-6">
          <p>{list.error.message}</p>
          <Button variant="secondary" size="sm" className="mt-3" onClick={list.reload}>
            Try again
          </Button>
        </Alert>
      ) : (
        <div className="mt-6">
          <DataTable columns={columns} rows={list.data ?? []} rowKey={(b) => b.barangay_id} loading={list.loading} emptyMessage="No barangays match these filters." />
        </div>
      )}

      {editing && (
        <BarangayForm
          barangay={editing === 'new' ? null : editing}
          onClose={() => setEditing(null)}
          onSaved={() => {
            setEditing(null)
            list.reload()
          }}
        />
      )}

      <ConfirmDialog
        open={toggling !== null}
        title={toggling?.status === 'active' ? 'Deactivate barangay' : 'Reactivate barangay'}
        confirmLabel={toggling?.status === 'active' ? 'Deactivate' : 'Reactivate'}
        destructive={toggling?.status === 'active'}
        loading={busy}
        onConfirm={() => void toggleStatus()}
        onCancel={() => setToggling(null)}
      >
        {toggling?.status === 'active' ? (
          <p>
            <strong>{toggling.barangay_name}</strong> will be hidden from the public forms and from new configuration links. Existing concerns and offices keep it.
          </p>
        ) : (
          <p>
            <strong>{toggling?.barangay_name}</strong> will be available again on the public forms.
          </p>
        )}
      </ConfirmDialog>
    </div>
  )
}
