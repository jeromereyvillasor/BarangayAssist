import { Button } from '../common/Button'
import type { PaginationMeta } from '../../types/api'

/** "Showing x–y of z" with previous/next controls for paginated lists. */
export function Pagination({ meta, onPage }: { meta: PaginationMeta | undefined; onPage: (page: number) => void }) {
  if (!meta || meta.total === 0) return null

  return (
    <div className="mt-4 flex flex-col gap-3 text-sm sm:flex-row sm:items-center sm:justify-between">
      <p className="text-ink-muted">
        Showing {meta.from}–{meta.to} of {meta.total}
      </p>
      {meta.last_page > 1 && (
        <div className="flex items-center gap-2">
          <Button variant="secondary" size="sm" disabled={meta.current_page <= 1} onClick={() => onPage(meta.current_page - 1)}>
            Previous
          </Button>
          <span className="px-2 text-ink-muted">
            Page {meta.current_page} of {meta.last_page}
          </span>
          <Button variant="secondary" size="sm" disabled={meta.current_page >= meta.last_page} onClick={() => onPage(meta.current_page + 1)}>
            Next
          </Button>
        </div>
      )}
    </div>
  )
}
