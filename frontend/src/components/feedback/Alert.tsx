import type { ReactNode } from 'react'
import { cn } from '../../utils/cn'

type AlertTone = 'info' | 'success' | 'warning' | 'danger'

const tones: Record<AlertTone, string> = {
  info: 'border-l-brand bg-brand-soft/60',
  success: 'border-l-success bg-success-soft',
  warning: 'border-l-warning bg-warning-soft',
  danger: 'border-l-danger bg-danger-soft',
}

/** Inline message block with a left rule; used for notices and errors. */
export function Alert({ tone = 'info', title, children, className }: { tone?: AlertTone; title?: string; children: ReactNode; className?: string }) {
  return (
    <div role={tone === 'danger' ? 'alert' : 'note'} className={cn('border-l-[3px] px-4 py-3 text-sm', tones[tone], className)}>
      {title && <p className="font-semibold text-ink">{title}</p>}
      <div className={cn('text-ink', title && 'mt-0.5')}>{children}</div>
    </div>
  )
}
