import type { ReactNode } from 'react'
import { cn } from '../../utils/cn'
import { Spinner } from '../common/Spinner'

export interface Column<T> {
  key: string
  header: string
  render: (row: T) => ReactNode
  className?: string
}

interface DataTableProps<T> {
  columns: Column<T>[]
  rows: T[]
  rowKey: (row: T) => string | number
  loading?: boolean
  emptyMessage?: string
  onRowClick?: (row: T) => void
}

/** Plain, bordered data table with loading and empty states. */
export function DataTable<T>({ columns, rows, rowKey, loading, emptyMessage = 'No records found.', onRowClick }: DataTableProps<T>) {
  return (
    <div className="overflow-x-auto rounded-md border border-line bg-surface">
      <table className="w-full border-collapse text-left text-sm">
        <thead>
          <tr className="border-b border-line bg-subtle">
            {columns.map((col) => (
              <th key={col.key} scope="col" className={cn('px-4 py-2.5 text-label text-ink-muted', col.className)}>
                {col.header}
              </th>
            ))}
          </tr>
        </thead>
        <tbody>
          {loading ? (
            <tr>
              <td colSpan={columns.length} className="px-4 py-10 text-center text-ink-muted">
                <Spinner className="mr-2 align-middle text-brand" /> Loading records
              </td>
            </tr>
          ) : rows.length === 0 ? (
            <tr>
              <td colSpan={columns.length} className="px-4 py-10 text-center text-ink-muted">
                {emptyMessage}
              </td>
            </tr>
          ) : (
            rows.map((row) => (
              <tr
                key={rowKey(row)}
                onClick={onRowClick ? () => onRowClick(row) : undefined}
                className={cn('border-b border-line last:border-b-0', onRowClick && 'cursor-pointer hover:bg-brand-soft/50')}
              >
                {columns.map((col) => (
                  <td key={col.key} className={cn('px-4 py-3 align-top', col.className)}>
                    {col.render(row)}
                  </td>
                ))}
              </tr>
            ))
          )}
        </tbody>
      </table>
    </div>
  )
}
