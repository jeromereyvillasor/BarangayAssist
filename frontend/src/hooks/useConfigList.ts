import { useState } from 'react'
import { useAsync } from './useAsync'

/**
 * List state for a configuration page: draft filters (edited in the filter
 * bar), applied filters (sent to the API), and the current page.
 */
export function useConfigList<F extends Record<string, string>, R>(initial: F, load: (params: F & { page: number }) => Promise<R>) {
  const [draft, setDraft] = useState<F>(initial)
  const [applied, setApplied] = useState<F>(initial)
  const [page, setPage] = useState(1)
  const result = useAsync(() => load({ ...applied, page }), [JSON.stringify(applied), page])

  return {
    ...result,
    draft,
    setDraft,
    page,
    setPage,
    apply: () => {
      setApplied(draft)
      setPage(1)
    },
    clear: () => {
      setDraft(initial)
      setApplied(initial)
      setPage(1)
    },
    hasFilters: Object.values(applied).some((value) => value !== ''),
  }
}
