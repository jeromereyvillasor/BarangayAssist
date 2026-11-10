import type { EventRequestDecision } from '../../types/eventRequest'
import type { EventRequestStatus } from '../../types/staff'
import { cn } from '../../utils/cn'
import { formatDateTime } from '../../utils/format'
import { eventRequestDecisionLabels, eventRequestStatusLabels } from '../../utils/labels'

export interface EventTimelineEntry {
  key: string | number
  decision: EventRequestDecision
  status: EventRequestStatus
  remarks: string | null
  updatedAt: string
  /** Staff-only: who recorded the entry and whether the requester sees it. */
  meta?: string
  internal?: boolean
}

/** Recorded decisions and updates of an event request, newest first. */
export function EventRequestTimeline({ entries }: { entries: EventTimelineEntry[] }) {
  if (entries.length === 0) {
    return <p className="text-sm text-ink-muted">No updates have been recorded yet.</p>
  }

  return (
    <ol className="border-l-2 border-line pl-5">
      {entries.map((entry) => (
        <li key={entry.key} className="relative pb-5 last:pb-0">
          <span
            className={cn('absolute top-1.5 -left-[27px] h-3 w-3 rounded-full border-2 bg-surface', entry.internal ? 'border-dashed border-ink-muted' : 'border-brand')}
            aria-hidden="true"
          />
          <p className="text-sm font-semibold">
            {eventRequestDecisionLabels[entry.decision]}
            {entry.decision !== 'internal_note' && entry.decision !== 'submitted' && (
              <span className="ml-2 text-xs font-medium text-ink-muted">{eventRequestStatusLabels[entry.status]}</span>
            )}
          </p>
          <p className="text-xs text-ink-muted">
            {formatDateTime(entry.updatedAt)}
            {entry.meta && <> · {entry.meta}</>}
          </p>
          {entry.remarks && <p className={cn('mt-1 text-sm whitespace-pre-line', entry.internal && 'border-l-2 border-line pl-3 text-ink-muted')}>{entry.remarks}</p>}
        </li>
      ))}
    </ol>
  )
}
