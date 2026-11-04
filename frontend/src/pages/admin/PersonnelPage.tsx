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
import { Pagination } from '../../components/tables/Pagination'
import { useAsync } from '../../hooks/useAsync'
import { useConfigList } from '../../hooks/useConfigList'
import { adminService } from '../../services/admin/adminService'
import { toApiError } from '../../services/api/client'
import { toast } from '../../store/toastStore'
import type { PersonnelRecord } from '../../types/admin'
import { applyServerErrors } from '../../utils/formErrors'
import { roleLabels } from '../../utils/labels'

const createSchema = z.object({
  user_id: z.string().min(1, 'Select a staff account.'),
  office_id: z.string().min(1, 'Select an office.'),
  position: z.string().trim().min(2, 'Enter the position.').max(120),
})
const editSchema = z.object({ position: z.string().trim().min(2, 'Enter the position.').max(120) })
type CreateValues = z.infer<typeof createSchema>
type EditValues = z.infer<typeof editSchema>

function CreatePersonnelForm({ onClose, onSaved }: { onClose: () => void; onSaved: () => void }) {
  const lookups = useAsync(adminService.lookups)
  const [formError, setFormError] = useState<string | null>(null)
  const { register, handleSubmit, setError, formState } = useForm<CreateValues>({
    resolver: zodResolver(createSchema),
    defaultValues: { user_id: '', office_id: '', position: '' },
  })

  async function save(values: CreateValues) {
    setFormError(null)
    try {
      await adminService.createPersonnel({ user_id: Number(values.user_id), office_id: Number(values.office_id), position: values.position })
      toast.success('Personnel record added.')
      onSaved()
    } catch (error) {
      setFormError(applyServerErrors(error, ['user_id', 'office_id', 'position'], setError))
    }
  }

  const accounts = lookups.data?.staff_accounts.filter((a) => a.account_status === 'active') ?? []
  const offices = lookups.data?.offices.filter((o) => o.status === 'active') ?? []

  return (
    <FormModal open title="Link staff to an office" submitLabel="Add personnel record" submitting={formState.isSubmitting} error={formError} onSubmit={handleSubmit(save)} onClose={onClose}>
      {lookups.data && offices.length === 0 && <Alert tone="warning">There are no active offices yet. Add an office first.</Alert>}
      <Field label="Staff account" required error={formState.errors.user_id?.message} hint="Only active staff accounts are listed.">
        {(p) => (
          <Select {...p} {...register('user_id')} disabled={lookups.loading}>
            <option value="">Select account</option>
            {accounts.map((a) => (
              <option key={a.user_id} value={a.user_id}>
                {a.full_name} — {roleLabels[a.role_key]}
              </option>
            ))}
          </Select>
        )}
      </Field>
      <Field label="Office" required error={formState.errors.office_id?.message}>
        {(p) => (
          <Select {...p} {...register('office_id')} disabled={lookups.loading}>
            <option value="">Select office</option>
            {offices.map((o) => (
              <option key={o.office_id} value={o.office_id}>
                {o.office_name}
                {o.barangay_name ? ` (${o.barangay_name})` : ' (Municipal)'}
              </option>
            ))}
          </Select>
        )}
      </Field>
      <Field label="Position" required error={formState.errors.position?.message}>
        {(p) => <Input {...p} {...register('position')} />}
      </Field>
    </FormModal>
  )
}

function EditPersonnelForm({ record, onClose, onSaved }: { record: PersonnelRecord; onClose: () => void; onSaved: () => void }) {
  const [formError, setFormError] = useState<string | null>(null)
  const { register, handleSubmit, setError, formState } = useForm<EditValues>({
    resolver: zodResolver(editSchema),
    defaultValues: { position: record.position },
  })

  async function save(values: EditValues) {
    setFormError(null)
    try {
      await adminService.updatePersonnel(record.personnel_id, values)
      toast.success('Personnel record updated.')
      onSaved()
    } catch (error) {
      setFormError(applyServerErrors(error, ['position'], setError))
    }
  }

  return (
    <FormModal open title="Edit personnel record" submitLabel="Save changes" submitting={formState.isSubmitting} error={formError} onSubmit={handleSubmit(save)} onClose={onClose}>
      <dl className="grid grid-cols-[7rem_1fr] gap-y-1 text-sm">
        <dt className="text-ink-muted">Staff</dt>
        <dd>{record.account.full_name}</dd>
        <dt className="text-ink-muted">Office</dt>
        <dd>{record.office.office_name}</dd>
      </dl>
      <Field label="Position" required error={formState.errors.position?.message}>
        {(p) => <Input {...p} {...register('position')} />}
      </Field>
      <p className="text-xs text-ink-muted">To move someone to another office, deactivate this record and add a new one, so assignment history stays accurate.</p>
    </FormModal>
  )
}

export function PersonnelPage() {
  const lookups = useAsync(adminService.lookups)
  const list = useConfigList({ search: '', office_id: '', status: '' }, (params) => adminService.personnel(params))
  const [creating, setCreating] = useState(false)
  const [editing, setEditing] = useState<PersonnelRecord | null>(null)
  const [toggling, setToggling] = useState<PersonnelRecord | null>(null)
  const [busy, setBusy] = useState(false)

  async function toggleStatus() {
    if (!toggling) return
    setBusy(true)
    try {
      await adminService.updatePersonnel(toggling.personnel_id, { status: toggling.status === 'active' ? 'inactive' : 'active' })
      toast.success(toggling.status === 'active' ? 'Personnel record deactivated.' : 'Personnel record reactivated.')
      setToggling(null)
      list.reload()
    } catch (error) {
      toast.error(toApiError(error).message)
    } finally {
      setBusy(false)
    }
  }

  const columns: Column<PersonnelRecord>[] = [
    {
      key: 'staff',
      header: 'Staff',
      render: (r) => (
        <>
          <p className="font-medium">{r.account.full_name}</p>
          <p className="text-xs text-ink-muted">
            {r.account.role_key ? roleLabels[r.account.role_key] : '—'}
            {r.account.account_status !== 'active' && ` · account ${r.account.account_status}`}
          </p>
        </>
      ),
    },
    {
      key: 'office',
      header: 'Office',
      render: (r) => (
        <>
          <p>{r.office.office_name}</p>
          <p className="text-xs text-ink-muted">
            {r.office.barangay_name ? `Barangay: ${r.office.barangay_name}` : 'Municipal'}
            {r.office.status !== 'active' && ' · office inactive'}
          </p>
        </>
      ),
    },
    { key: 'position', header: 'Position', render: (r) => r.position },
    { key: 'status', header: 'Status', render: (r) => <StatusBadge status={r.status} /> },
    {
      key: 'actions',
      header: 'Actions',
      className: 'text-right whitespace-nowrap',
      render: (r) => (
        <div className="flex justify-end gap-1">
          <Button variant="ghost" size="sm" onClick={() => setEditing(r)} aria-label={`Edit ${r.account.full_name} at ${r.office.office_name}`}>
            Edit
          </Button>
          <Button variant="ghost" size="sm" onClick={() => setToggling(r)} aria-label={`${r.status === 'active' ? 'Deactivate' : 'Activate'} ${r.account.full_name} at ${r.office.office_name}`}>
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
        title="Personnel"
        description="Links between staff accounts and the offices they work in. Only personnel records can later receive concern assignments."
        actions={<Button onClick={() => setCreating(true)}>Link staff to office</Button>}
      />

      <form
        onSubmit={(e) => {
          e.preventDefault()
          list.apply()
        }}
        className="mt-6 grid gap-4 border border-line bg-surface p-4 sm:grid-cols-2 lg:grid-cols-[1.4fr_1.2fr_0.8fr_auto] lg:items-end"
        aria-label="Filter personnel"
      >
        <Field label="Search" showOptional={false}>
          {(p) => <Input {...p} value={list.draft.search} onChange={(e) => list.setDraft({ ...list.draft, search: e.target.value })} placeholder="Name, email, or position" />}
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
          {list.hasFilters && (
            <Button variant="ghost" onClick={list.clear}>
              Clear
            </Button>
          )}
        </div>
      </form>

      {list.error ? (
        <Alert tone="danger" title="The personnel list could not be loaded." className="mt-6">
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
            rowKey={(r) => r.personnel_id}
            loading={list.loading}
            emptyMessage={list.hasFilters ? 'No personnel records match these filters.' : 'No personnel records yet. Add offices first, then link staff accounts to them.'}
          />
          <Pagination meta={list.data?.meta} onPage={list.setPage} />
        </div>
      )}

      {creating && (
        <CreatePersonnelForm
          onClose={() => setCreating(false)}
          onSaved={() => {
            setCreating(false)
            list.reload()
          }}
        />
      )}
      {editing && (
        <EditPersonnelForm
          record={editing}
          onClose={() => setEditing(null)}
          onSaved={() => {
            setEditing(null)
            list.reload()
          }}
        />
      )}

      <ConfirmDialog
        open={toggling !== null}
        title={toggling?.status === 'active' ? 'Deactivate personnel record' : 'Reactivate personnel record'}
        confirmLabel={toggling?.status === 'active' ? 'Deactivate' : 'Reactivate'}
        destructive={toggling?.status === 'active'}
        loading={busy}
        onConfirm={() => void toggleStatus()}
        onCancel={() => setToggling(null)}
      >
        {toggling?.status === 'active' ? (
          <p>
            <strong>{toggling.account.full_name}</strong> will no longer be available in <strong>{toggling.office.office_name}</strong> for routing or new assignments. The
            record and its history are kept.
          </p>
        ) : (
          <p>
            <strong>{toggling?.account.full_name}</strong> will be available again in <strong>{toggling?.office.office_name}</strong>. The account and office must both be active.
          </p>
        )}
      </ConfirmDialog>
    </div>
  )
}
