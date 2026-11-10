import { Alert } from '../../../components/feedback/Alert'
import { Button } from '../../../components/common/Button'
import { Container } from '../../../components/common/Container'
import { Spinner } from '../../../components/common/Spinner'
import { useAsync } from '../../../hooks/useAsync'
import { lookupService } from '../../../services/api/lookups'

/** Lists the barangays currently configured in the system (read from the database). */
export function CoverageSection() {
  const { data, error, loading, reload } = useAsync(lookupService.barangays)

  return (
    <section id="coverage" aria-labelledby="coverage-heading" className="border-b border-line bg-surface py-16">
      <Container>
        <div className="grid gap-8 lg:grid-cols-[1fr_2fr]">
          <div>
            <p className="text-eyebrow text-brand">Coverage</p>
            <h2 id="coverage-heading" className="text-title mt-1">
              Barangays served
            </h2>
            <p className="mt-3 text-ink-muted">
              BarangayAssist is configured for barangays across the municipality. The list is maintained by the LGU administrator.
            </p>
            {data && <p className="mt-4 text-sm font-medium">{data.length} barangays currently listed</p>}
          </div>

          <div>
            {loading && (
              <p className="flex items-center gap-2 text-sm text-ink-muted">
                <Spinner size="sm" className="text-brand" /> Loading barangay list
              </p>
            )}
            {error && (
              <Alert tone="danger" title="The barangay list could not be loaded.">
                <p>{error.message}</p>
                <Button variant="secondary" size="sm" className="mt-3" onClick={reload}>
                  Try again
                </Button>
              </Alert>
            )}
            {data && data.length === 0 && <p className="text-sm text-ink-muted">No barangays have been configured yet.</p>}
            {data && data.length > 0 && (
              <ul className="grid grid-cols-2 border-t border-l border-line sm:grid-cols-3 md:grid-cols-4">
                {data.map((b) => (
                  <li key={b.barangay_id} className="border-r border-b border-line px-3 py-2 text-sm">
                    {b.barangay_name}
                  </li>
                ))}
              </ul>
            )}
          </div>
        </div>
      </Container>
    </section>
  )
}
