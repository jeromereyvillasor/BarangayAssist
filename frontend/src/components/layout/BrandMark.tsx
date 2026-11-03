import { Link } from 'react-router-dom'
import { cn } from '../../utils/cn'

/** Wordmark: a solid brand square with initials, followed by the system name. */
export function BrandMark({ inverted = false, compact = false }: { inverted?: boolean; compact?: boolean }) {
  return (
    <Link to="/" className="flex items-center gap-2.5 no-underline" aria-label="BarangayAssist home">
      <span
        aria-hidden="true"
        className={cn(
          'flex h-8 w-8 items-center justify-center rounded-sm text-[13px] font-bold tracking-tight',
          inverted ? 'bg-white text-brand' : 'bg-brand text-white',
        )}
      >
        BA
      </span>
      <span className="flex flex-col leading-tight">
        <span className={cn('text-[15px] font-semibold tracking-tight', inverted ? 'text-white' : 'text-ink')}>BarangayAssist</span>
        {!compact && (
          <span className={cn('text-[11px]', inverted ? 'text-white/70' : 'text-ink-muted')}>Municipality of Bongabong</span>
        )}
      </span>
    </Link>
  )
}
