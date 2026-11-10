import { Check } from 'lucide-react'
import type { ConcernStatus } from '../../types/staff'
import { cn } from '../../utils/cn'
import { formatDateTime } from '../../utils/format'
import { concernStatusLabels } from '../../utils/labels'

const ORDER: ConcernStatus[] = ['submitted', 'for_review', 'assigned', 'in_progress', 'resolved']

/** The five documented concern stages, with the current one highlighted (research Fig. 3.7). */
export function ConcernProgress({ status }: { status: ConcernStatus }) {
  const current = ORDER.indexOf(status)

  return (
    <ol className="grid grid-cols-1 gap-2 sm:grid-cols-5 sm:gap-0" aria-label="Concern progress">
      {ORDER.map((step, i) => {
        const done = i < current
        const active = i === current
        return (
          <li key={step} className="flex items-center gap-3 sm:flex-col sm:items-stretch sm:gap-2" aria-current={active ? 'step' : undefined}>
            <div className="flex items-center sm:w-full">
              <span
                className={cn(
                  'flex h-6 w-6 shrink-0 items-center justify-center rounded-full border-2 text-[11px] font-semibold',
                  done && 'border-brand bg-brand text-white',
                  active && 'border-brand bg-surface text-brand',
                  !done && !active && 'border-line-strong bg-surface text-ink-muted',
                )}
              >
                {done ? <Check size={13} strokeWidth={3} aria-hidden="true" /> : i + 1}
              </span>
              {i < ORDER.length - 1 && <span className={cn('hidden h-0.5 flex-1 sm:block', i < current ? 'bg-brand' : 'bg-line')} aria-hidden="true" />}
            </div>
            <span className={cn('text-sm', active ? 'font-semibold text-ink' : done ? 'text-ink' : 'text-ink-muted')}>
              {concernStatusLabels[step]}
              <span className="sr-only">{done ? ' (completed)' : active ? ' (current)' : ' (not yet reached)'}</span>
            </span>
          </li>
        )
      })}
    </ol>
  )
}

export interface TimelineEntry {
  key: string | number
  status: ConcernStatus
  remarks: string | null
  updatedAt: string
  isResolution?: boolean
  /** Staff-only details, e.g. who recorded the entry and whether residents can see it. */
  meta?: string
}

/** Chronological list of recorded status entries. */
export function StatusTimeline({ entries }: { entries: TimelineEntry[] }) {
  if (entries.length === 0) {
    return <p className="text-sm text-ink-muted">No status updates have been recorded yet.</p>
  }

  return (
    <ol className="border-l-2 border-line pl-5">
      {entries.map((entry) => (
        <li key={entry.key} className="relative pb-5 last:pb-0">
          <span className="absolute top-1.5 -left-[27px] h-3 w-3 rounded-full border-2 border-brand bg-surface" aria-hidden="true" />
          <p className="text-sm font-semibold">
            {concernStatusLabels[entry.status]}
            {entry.isResolution && <span className="ml-2 text-xs font-medium text-success">Resolution</span>}
          </p>
          <p className="text-xs text-ink-muted">
            {formatDateTime(entry.updatedAt)}
            {entry.meta && <> · {entry.meta}</>}
          </p>
          {entry.remarks && <p className="mt-1 text-sm whitespace-pre-line">{entry.remarks}</p>}
        </li>
      ))}
    </ol>
  )
}
