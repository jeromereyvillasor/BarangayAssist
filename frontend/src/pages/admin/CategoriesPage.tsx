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
import { useConfigList } from '../../hooks/useConfigList'
import { adminService } from '../../services/admin/adminService'
import { toApiError } from '../../services/api/client'
import { toast } from '../../store/toastStore'
import type { CategoryRecord } from '../../types/admin'
import { applyServerErrors } from '../../utils/formErrors'

const schema = z.object({
  category_name: z.string().trim().min(2, 'Enter the category name.').max(120),
  description: z.string().trim().max(255),
})
type Values = z.infer<typeof schema>

function CategoryForm({ category, onClose, onSaved }: { category: CategoryRecord | null; onClose: () => void; onSaved: () => void }) {
  const [formError, setFormError] = useState<string | null>(null)
  const { register, handleSubmit, setError, formState } = useForm<Values>({
    resolver: zodResolver(schema),
    defaultValues: { category_name: category?.category_name ?? '', description: category?.description ?? '' },
  })

  async function save(values: Values) {
    setFormError(null)
    try {
      if (category) await adminService.updateCategory(category.category_id, values)
      else await adminService.createCategory(values)
      toast.success(category ? 'Category updated.' : 'Category added.')
      onSaved()
    } catch (error) {
      setFormError(applyServerErrors(error, ['category_name', 'description'], setError))
    }
  }

  return (
    <FormModal open title={category ? 'Edit category' : 'Add category'} submitLabel={category ? 'Save changes' : 'Add category'} submitting={formState.isSubmitting} error={formError} onSubmit={handleSubmit(save)} onClose={onClose}>
      <Field label="Category name" required error={formState.errors.category_name?.message}>
        {(p) => <Input {...p} {...register('category_name')} />}
      </Field>
      <Field label="Description" error={formState.errors.description?.message} hint="Examples of concerns in this category; also helps the future AI-assisted classification.">
        {(p) => <Textarea {...p} {...register('description')} rows={3} maxLength={255} />}
      </Field>
    </FormModal>
  )
}

export function CategoriesPage() {
  const list = useConfigList({ search: '', status: '' }, (params) => adminService.categories(params))
  const [editing, setEditing] = useState<CategoryRecord | 'new' | null>(null)
  const [toggling, setToggling] = useState<CategoryRecord | null>(null)
  const [busy, setBusy] = useState(false)

  async function toggleStatus() {
    if (!toggling) return
    setBusy(true)
    try {
      await adminService.updateCategory(toggling.category_id, { status: toggling.status === 'active' ? 'inactive' : 'active' })
      toast.success(toggling.status === 'active' ? 'Category deactivated.' : 'Category reactivated.')
      setToggling(null)
      list.reload()
    } catch (error) {
      toast.error(toApiError(error).message)
    } finally {
      setBusy(false)
    }
  }

  const columns: Column<CategoryRecord>[] = [
    {
      key: 'name',
      header: 'Category',
      render: (c) => (
        <>
          <p className="font-medium">{c.category_name}</p>
          {c.description && <p className="mt-0.5 text-xs text-ink-muted">{c.description}</p>}
        </>
      ),
    },
    { key: 'routes', header: 'Active routes', className: 'text-right', render: (c) => <span className="tabular-nums">{c.active_routing_count}</span> },
    { key: 'concerns', header: 'Concerns', className: 'text-right', render: (c) => <span className="tabular-nums">{c.concern_count}</span> },
    { key: 'status', header: 'Status', render: (c) => <StatusBadge status={c.status} /> },
    {
      key: 'actions',
      header: 'Actions',
      className: 'text-right whitespace-nowrap',
      render: (c) => (
        <div className="flex justify-end gap-1">
          <Button variant="ghost" size="sm" onClick={() => setEditing(c)} aria-label={`Edit ${c.category_name}`}>
            Edit
          </Button>
          <Button variant="ghost" size="sm" onClick={() => setToggling(c)} aria-label={`${c.status === 'active' ? 'Deactivate' : 'Activate'} ${c.category_name}`}>
            {c.status === 'active' ? 'Deactivate' : 'Activate'}
          </Button>
        </div>
      ),
    },
  ]

  return (
    <div className="mx-auto max-w-6xl">
      <PageHeader
        eyebrow="Configuration"
        title="Concern categories"
        description="Categories used to classify citizen concerns. The initial list comes from the research design and is subject to LGU confirmation."
        actions={<Button onClick={() => setEditing('new')}>Add category</Button>}
      />

      <form
        onSubmit={(e) => {
          e.preventDefault()
          list.apply()
        }}
        className="mt-6 grid gap-4 border border-line bg-surface p-4 sm:grid-cols-[1.4fr_0.8fr_auto] sm:items-end"
        aria-label="Filter categories"
      >
        <Field label="Search" showOptional={false}>
          {(p) => <Input {...p} value={list.draft.search} onChange={(e) => list.setDraft({ ...list.draft, search: e.target.value })} placeholder="Category name" />}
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
        <Alert tone="danger" title="The categories could not be loaded." className="mt-6">
          <p>{list.error.message}</p>
          <Button variant="secondary" size="sm" className="mt-3" onClick={list.reload}>
            Try again
          </Button>
        </Alert>
      ) : (
        <div className="mt-6">
          <DataTable columns={columns} rows={list.data ?? []} rowKey={(c) => c.category_id} loading={list.loading} emptyMessage="No categories match these filters." />
        </div>
      )}

      {editing && (
        <CategoryForm
          category={editing === 'new' ? null : editing}
          onClose={() => setEditing(null)}
          onSaved={() => {
            setEditing(null)
            list.reload()
          }}
        />
      )}

      <ConfirmDialog
        open={toggling !== null}
        title={toggling?.status === 'active' ? 'Deactivate category' : 'Reactivate category'}
        confirmLabel={toggling?.status === 'active' ? 'Deactivate' : 'Reactivate'}
        destructive={toggling?.status === 'active'}
        loading={busy}
        onConfirm={() => void toggleStatus()}
        onCancel={() => setToggling(null)}
      >
        {toggling?.status === 'active' ? (
          <p>
            <strong>{toggling.category_name}</strong> will no longer be offered for classification or routing. Concerns already in this category keep it.
          </p>
        ) : (
          <p>
            <strong>{toggling?.category_name}</strong> will be available again for classification and routing.
          </p>
        )}
      </ConfirmDialog>
    </div>
  )
}
