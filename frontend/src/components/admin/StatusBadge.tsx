import { Badge } from '../common/Badge'
import type { AccountStatus, RecordStatus } from '../../types/admin'

const labels: Record<AccountStatus, string> = { active: 'Active', inactive: 'Inactive', locked: 'Locked' }

/** Active / Inactive / Locked status for configuration records and accounts. */
export function StatusBadge({ status }: { status: RecordStatus | AccountStatus | null | undefined }) {
  if (!status) return <Badge>Unknown</Badge>
  return <Badge tone={status === 'active' ? 'success' : status === 'locked' ? 'danger' : 'neutral'}>{labels[status]}</Badge>
}
