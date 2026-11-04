import { useState, type ComponentProps } from 'react'
import { useForm } from 'react-hook-form'
import { zodResolver } from '@hookform/resolvers/zod'
import { z } from 'zod'
import { FormModal } from '../../components/admin/FormModal'
import { StatusBadge } from '../../components/admin/StatusBadge'
import { Badge } from '../../components/common/Badge'
import { Button } from '../../components/common/Button'
import { PageHeader } from '../../components/common/PageHeader'
import { Alert } from '../../components/feedback/Alert'
import { Field } from '../../components/forms/Field'
import { Input, Select } from '../../components/forms/controls'
import { DataTable, type Column } from '../../components/tables/DataTable'
import { Pagination } from '../../components/tables/Pagination'
import { useConfigList } from '../../hooks/useConfigList'
import { adminService } from '../../services/admin/adminService'
import { toast } from '../../store/toastStore'
import type { StaffAccount } from '../../types/admin'
import type { RoleKey } from '../../types/auth'
import { formatDateTime } from '../../utils/format'
import { applyServerErrors } from '../../utils/formErrors'
import { roleLabels } from '../../utils/labels'

/** The only roles the web interface may assign (administrators use the create-admin command). */
const ASSIGNABLE: RoleKey[] = ['authorized_personnel', 'assigned_personnel']

const passwordFields = {
  password: z.string().min(12, 'The password must be at least 12 characters.').max(255),
  password_confirmation: z.string(),
}
const createSchema = z
  .object({
    full_name: z.string().trim().min(2, 'Enter the full name.').max(150),
    email: z.string().trim().min(1, 'Enter the email address.').email('Enter a valid email address.').max(190),
    role: z.enum(['authorized_personnel', 'assigned_personnel']),
    ...passwordFields,
  })
  .refine((v) => v.password === v.password_confirmation, { path: ['password_confirmation'], message: 'The passwords do not match.' })
const editSchema = z.object({
  full_name: z.string().trim().min(2, 'Enter the full name.').max(150),
  email: z.string().trim().min(1, 'Enter the email address.').email('Enter a valid email address.').max(190),
  role: z.enum(['authorized_personnel', 'assigned_personnel']),
  account_status: z.enum(['active', 'inactive', 'locked']),
})
const resetSchema = z.object(passwordFields).refine((v) => v.password === v.password_confirmation, {
  path: ['password_confirmation'],
  message: 'The passwords do not match.',
})

type CreateValues = z.infer<typeof createSchema>
type EditValues = z.infer<typeof editSchema>
type ResetValues = z.infer<typeof resetSchema>

function RoleSelect(props: ComponentProps<typeof Select>) {
  return (
    <Select {...props}>
      {ASSIGNABLE.map((role) => (
        <option key={role} value={role}>
          {roleLabels[role]}
        </option>
      ))}
    </Select>
  )
}

function CreateAccountForm({ onClose, onSaved }: { onClose: () => void; onSaved: () => void }) {
  const [formError, setFormError] = useState<string | null>(null)
  const { register, handleSubmit, setError, formState } = useForm<CreateValues>({
    resolver: zodResolver(createSchema),
    defaultValues: { full_name: '', email: '', role: 'authorized_personnel', password: '', password_confirmation: '' },
  })

  async function save(values: CreateValues) {
    setFormError(null)
    try {
      await adminService.createAccount(values)
      toast.success('Staff account created.')
      onSaved()
    } catch (error) {
      setFormError(applyServerErrors(error, ['full_name', 'email', 'role', 'password', 'password_confirmation'], setError))
    }
  }

  return (
    <FormModal open title="Add staff account" submitLabel="Create account" submitting={formState.isSubmitting} error={formError} onSubmit={handleSubmit(save)} onClose={onClose}>
      <Field label="Full name" required error={formState.errors.full_name?.message}>
        {(p) => <Input {...p} {...register('full_name')} autoComplete="off" />}
      </Field>
      <Field label="Email address" required error={formState.errors.email?.message} hint="Used to sign in. The system does not send email.">
        {(p) => <Input {...p} {...register('email')} type="email" autoComplete="off" />}
      </Field>
      <Field label="Role" required error={formState.errors.role?.message} hint="Administrator accounts can only be created with the create-admin command.">
        {(p) => <RoleSelect {...p} {...register('role')} />}
      </Field>
      <div className="grid gap-4 sm:grid-cols-2">
        <Field label="Initial password" required error={formState.errors.password?.message} hint="At least 12 characters.">
          {(p) => <Input {...p} {...register('password')} type="password" autoComplete="new-password" />}
        </Field>
        <Field label="Confirm password" required error={formState.errors.password_confirmation?.message}>
          {(p) => <Input {...p} {...register('password_confirmation')} type="password" autoComplete="new-password" />}
        </Field>
      </div>
      <p className="text-xs text-ink-muted">Give the initial password to the staff member in person or through an LGU-approved channel.</p>
    </FormModal>
  )
}

function EditAccountForm({ account, onClose, onSaved }: { account: StaffAccount; onClose: () => void; onSaved: () => void }) {
  const [formError, setFormError] = useState<string | null>(null)
  const { register, handleSubmit, setError, formState } = useForm<EditValues>({
    resolver: zodResolver(editSchema),
    defaultValues: {
      full_name: account.full_name,
      email: account.email,
      role: account.role.role_key as EditValues['role'],
      account_status: account.account_status,
    },
  })

  async function save(values: EditValues) {
    setFormError(null)
    try {
      await adminService.updateAccount(account.user_id, values)
      toast.success('Staff account updated.')
      onSaved()
    } catch (error) {
      setFormError(applyServerErrors(error, ['full_name', 'email', 'role', 'account_status'], setError))
    }
  }

  return (
    <FormModal open title="Edit staff account" submitLabel="Save changes" submitting={formState.isSubmitting} error={formError} onSubmit={handleSubmit(save)} onClose={onClose}>
      <Field label="Full name" required error={formState.errors.full_name?.message}>
        {(p) => <Input {...p} {...register('full_name')} />}
      </Field>
      <Field label="Email address" required error={formState.errors.email?.message}>
        {(p) => <Input {...p} {...register('email')} type="email" />}
      </Field>
      <div className="grid gap-4 sm:grid-cols-2">
        <Field label="Role" required error={formState.errors.role?.message}>
          {(p) => <RoleSelect {...p} {...register('role')} />}
        </Field>
        <Field label="Account status" required error={formState.errors.account_status?.message}>
          {(p) => (
            <Select {...p} {...register('account_status')}>
              <option value="active">Active</option>
              <option value="inactive">Inactive</option>
              <option value="locked">Locked</option>
            </Select>
          )}
        </Field>
      </div>
      <p className="text-xs text-ink-muted">An inactive or locked account is signed out on its next request. Accounts are never deleted, so their history stays intact.</p>
    </FormModal>
  )
}

function ResetPasswordForm({ account, onClose }: { account: StaffAccount; onClose: () => void }) {
  const [formError, setFormError] = useState<string | null>(null)
  const { register, handleSubmit, setError, formState } = useForm<ResetValues>({
    resolver: zodResolver(resetSchema),
    defaultValues: { password: '', password_confirmation: '' },
  })

  async function save(values: ResetValues) {
    setFormError(null)
    try {
      await adminService.resetPassword(account.user_id, values.password, values.password_confirmation)
      toast.success(`Password reset for ${account.full_name}.`)
      onClose()
    } catch (error) {
      setFormError(applyServerErrors(error, ['password', 'password_confirmation'], setError))
    }
  }

  return (
    <FormModal open title="Reset password" submitLabel="Reset password" submitting={formState.isSubmitting} error={formError} onSubmit={handleSubmit(save)} onClose={onClose}>
      <p className="text-sm">
        Set a new password for <strong>{account.full_name}</strong> ({account.email}).
      </p>
      <Field label="New password" required error={formState.errors.password?.message} hint="At least 12 characters.">
        {(p) => <Input {...p} {...register('password')} type="password" autoComplete="new-password" />}
      </Field>
      <Field label="Confirm new password" required error={formState.errors.password_confirmation?.message}>
        {(p) => <Input {...p} {...register('password_confirmation')} type="password" autoComplete="new-password" />}
      </Field>
    </FormModal>
  )
}

export function StaffAccountsPage() {
  const list = useConfigList({ search: '', role: '', status: '' }, (params) => adminService.accounts(params))
  const [creating, setCreating] = useState(false)
  const [editing, setEditing] = useState<StaffAccount | null>(null)
  const [resetting, setResetting] = useState<StaffAccount | null>(null)

  const columns: Column<StaffAccount>[] = [
    {
      key: 'name',
      header: 'Name',
      render: (a) => (
        <>
          <p className="font-medium">
            {a.full_name}
            {a.is_current_user && <span className="ml-2 text-xs font-normal text-ink-muted">(you)</span>}
          </p>
          <p className="text-xs text-ink-muted">{a.email}</p>
        </>
      ),
    },
    { key: 'role', header: 'Role', render: (a) => (a.role.role_key === 'administrator' ? <Badge tone="brand">{a.role.role_name}</Badge> : roleLabels[a.role.role_key]) },
    {
      key: 'offices',
      header: 'Offices',
      render: (a) =>
        a.offices.length === 0 ? (
          <span className="text-ink-muted">None</span>
        ) : (
          <ul className="space-y-0.5">
            {a.offices.map((o) => (
              <li key={o.personnel_id} className={o.status === 'active' ? '' : 'text-ink-muted line-through'}>
                {o.office_name} <span className="text-xs text-ink-muted">· {o.position}</span>
              </li>
            ))}
          </ul>
        ),
    },
    { key: 'login', header: 'Last sign-in', render: (a) => <span className="whitespace-nowrap">{formatDateTime(a.last_login_at)}</span> },
    { key: 'status', header: 'Status', render: (a) => <StatusBadge status={a.account_status} /> },
    {
      key: 'actions',
      header: 'Actions',
      className: 'text-right whitespace-nowrap',
      render: (a) =>
        a.editable ? (
          <div className="flex justify-end gap-1">
            <Button variant="ghost" size="sm" onClick={() => setEditing(a)} aria-label={`Edit ${a.full_name}`}>
              Edit
            </Button>
            <Button variant="ghost" size="sm" onClick={() => setResetting(a)} aria-label={`Reset password for ${a.full_name}`}>
              Reset password
            </Button>
          </div>
        ) : (
          <span className="text-xs text-ink-muted">{a.role.role_key === 'administrator' ? 'Managed by command line' : 'Read-only'}</span>
        ),
    },
  ]

  return (
    <div className="mx-auto max-w-6xl">
      <PageHeader
        eyebrow="Configuration"
        title="Staff accounts"
        description="Authorized Personnel and Assigned Personnel accounts. Accounts are deactivated, never deleted."
        actions={<Button onClick={() => setCreating(true)}>Add staff account</Button>}
      />

      <Alert className="mt-6 max-w-3xl">
        Administrator accounts cannot be created, changed, or promoted here. They are managed with the <code>php artisan barangayassist:create-admin</code> command.
      </Alert>

      <form
        onSubmit={(e) => {
          e.preventDefault()
          list.apply()
        }}
        className="mt-6 grid gap-4 border border-line bg-surface p-4 sm:grid-cols-2 lg:grid-cols-[1.4fr_1fr_0.8fr_auto] lg:items-end"
        aria-label="Filter accounts"
      >
        <Field label="Search" showOptional={false}>
          {(p) => <Input {...p} value={list.draft.search} onChange={(e) => list.setDraft({ ...list.draft, search: e.target.value })} placeholder="Name or email" />}
        </Field>
        <Field label="Role" showOptional={false}>
          {(p) => (
            <Select {...p} value={list.draft.role} onChange={(e) => list.setDraft({ ...list.draft, role: e.target.value })}>
              <option value="">All roles</option>
              {(Object.keys(roleLabels) as RoleKey[]).map((r) => (
                <option key={r} value={r}>
                  {roleLabels[r]}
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
              <option value="locked">Locked</option>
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
        <Alert tone="danger" title="The account list could not be loaded." className="mt-6">
          <p>{list.error.message}</p>
          <Button variant="secondary" size="sm" className="mt-3" onClick={list.reload}>
            Try again
          </Button>
        </Alert>
      ) : (
        <div className="mt-6">
          <DataTable columns={columns} rows={list.data?.data ?? []} rowKey={(a) => a.user_id} loading={list.loading} emptyMessage="No accounts match these filters." />
          <Pagination meta={list.data?.meta} onPage={list.setPage} />
        </div>
      )}

      {creating && (
        <CreateAccountForm
          onClose={() => setCreating(false)}
          onSaved={() => {
            setCreating(false)
            list.reload()
          }}
        />
      )}
      {editing && (
        <EditAccountForm
          account={editing}
          onClose={() => setEditing(null)}
          onSaved={() => {
            setEditing(null)
            list.reload()
          }}
        />
      )}
      {resetting && <ResetPasswordForm account={resetting} onClose={() => setResetting(null)} />}
    </div>
  )
}
