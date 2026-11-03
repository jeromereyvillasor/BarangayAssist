import { ButtonLink } from '../../components/common/Button'
import { Container } from '../../components/common/Container'
import { PageHeader } from '../../components/common/PageHeader'
import { Alert } from '../../components/feedback/Alert'

interface ModulePendingPageProps {
  title: string
  description: string
  phase: string
}

/**
 * Honest placeholder for routes whose module is scheduled for a later
 * development phase. It performs no fake submission or lookup.
 */
export function ModulePendingPage({ title, description, phase }: ModulePendingPageProps) {
  return (
    <Container className="py-12">
      <PageHeader title={title} description={description} />
      <Alert tone="warning" title="This module is not yet available" className="mt-8 max-w-2xl">
        It is scheduled for {phase} of development. No information can be submitted or retrieved on this page yet.
      </Alert>
      <div className="mt-6">
        <ButtonLink to="/" variant="secondary">
          Return to home
        </ButtonLink>
      </div>
    </Container>
  )
}
