import { X } from 'lucide-react'
import { useToastStore, type ToastTone } from '../../store/toastStore'
import { cn } from '../../utils/cn'

const rule: Record<ToastTone, string> = {
  success: 'border-l-success',
  error: 'border-l-danger',
  info: 'border-l-brand',
}

/** Renders queued toast messages. Mounted once at the application root. */
export function Toaster() {
  const { toasts, dismiss } = useToastStore()

  return (
    <div aria-live="polite" className="pointer-events-none fixed right-4 bottom-4 z-50 flex w-[calc(100%-2rem)] max-w-sm flex-col gap-2">
      {toasts.map((t) => (
        <div
          key={t.id}
          role={t.tone === 'error' ? 'alert' : 'status'}
          className={cn('pointer-events-auto flex items-start gap-3 rounded-md border border-line border-l-[3px] bg-surface px-4 py-3 text-sm shadow-overlay', rule[t.tone])}
        >
          <p className="flex-1">{t.message}</p>
          <button type="button" onClick={() => dismiss(t.id)} className="text-ink-muted hover:text-ink" aria-label="Dismiss notification">
            <X size={16} />
          </button>
        </div>
      ))}
    </div>
  )
}
