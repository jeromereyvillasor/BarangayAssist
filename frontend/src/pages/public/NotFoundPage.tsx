import { ButtonLink } from '../../components/common/Button'
import { Container } from '../../components/common/Container'

export function NotFoundPage() {
  return (
    <Container className="py-20">
      <p className="text-eyebrow text-brand">Error 404</p>
      <h1 className="text-title mt-1">Page not found</h1>
      <p className="mt-2 max-w-lg text-ink-muted">The page you are looking for does not exist or may have been moved.</p>
      <ButtonLink to="/" className="mt-6">
        Return to home
      </ButtonLink>
    </Container>
  )
}
