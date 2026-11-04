import { useState, type ReactNode } from 'react'
import { Badge } from '../common/Badge'
import { Button } from '../common/Button'
import { Alert } from '../feedback/Alert'
import { toApiError } from '../../services/api/client'
import { concernService } from '../../services/concerns/concernService'
import { toast } from '../../store/toastStore'
import type { AiRecommendation, StaffConcernDetail } from '../../types/concern'
import { formatDateTime } from '../../utils/format'

const unavailableText: Record<NonNullable<AiRecommendation['unavailable_reason']>, string> = {
  not_configured: 'The AI service is not configured.',
  service_unavailable: 'The AI service could not be reached.',
  invalid_response: 'The AI service returned an answer that could not be used.',
}

function Row({ label, children }: { label: string; children: ReactNode }) {
  return (
    <div className="border-b border-line py-2.5 sm:grid sm:grid-cols-[11rem_1fr] sm:gap-4">
      <dt className="text-label text-ink-muted">{label}</dt>
      <dd className="mt-0.5 text-sm sm:mt-0">{children}</dd>
    </div>
  )
}

function inactive(status: string | null | undefined) {
  return status && status !== 'active' ? <span className="text-ink-muted"> (now inactive)</span> : null
}

/**
 * The original AI suggestion, read-only and clearly advisory (research Figure 3.9).
 * It never shows a numeric confidence; an uncertain suggestion gets a warning instead.
 */
export function AiRecommendationPanel({ concern }: { concern: StaffConcernDetail }) {
  const ai = concern.ai_recommendation
  const [requesting, setRequesting] = useState(false)

  async function requestAnalysis() {
    setRequesting(true)
    try {
      await concernService.requestAnalysis(concern.concern_id)
      toast.success('A new AI analysis has been queued. Reload this page in a moment to see the result.')
    } catch (error) {
      toast.error(toApiError(error).message)
    } finally {
      setRequesting(false)
    }
  }

  return (
    <div className="border border-line bg-subtle/60 p-4" aria-labelledby="ai-suggestion-heading">
      <div className="flex flex-wrap items-center justify-between gap-2">
        <h3 id="ai-suggestion-heading" className="text-sm font-semibold">
          AI suggestion
        </h3>
        <Badge tone="neutral">Advisory only</Badge>
      </div>

      {!ai && (
        <p className="mt-3 text-sm text-ink-muted">
          No AI analysis has been recorded for this concern.
          {concern.permissions.can_review && ' You can classify it manually.'}
        </p>
      )}

      {ai && !ai.has_suggestion && (
        <div className="mt-3 space-y-2 text-sm">
          {ai.result_status === 'completed' ? (
            <Alert tone="warning">
              The AI service did not match this concern to a listed category.{concern.permissions.can_review && ' Classify it manually.'}
            </Alert>
          ) : (
            <p>No AI suggestion is available.{concern.permissions.can_review && ' Classify this concern manually.'}</p>
          )}
          {ai.unavailable_reason && <p className="text-ink-muted">{unavailableText[ai.unavailable_reason]}</p>}
        </div>
      )}

      {ai?.has_suggestion && (
        <>
          {ai.uncertain && (
            <Alert tone="warning" className="mt-3">
              The AI service marked this suggestion as uncertain. Review it carefully.
            </Alert>
          )}
          <dl className="mt-3 border-t border-line">
            <Row label="Suggested category">
              {ai.category?.category_name}
              {inactive(ai.category?.status)}
            </Row>
            <Row label="Suggested destination">
              {ai.office ? (
                <>
                  {ai.office.office_name}
                  {inactive(ai.office.status)}
                </>
              ) : (
                <span className="text-ink-muted">No configured destination for this category and barangay</span>
              )}
            </Row>
            {ai.personnel && (
              <Row label="Suggested personnel">
                {ai.personnel.full_name} · {ai.personnel.position}
              </Row>
            )}
            {ai.reason && <Row label="Reason given">{ai.reason}</Row>}
          </dl>
        </>
      )}

      {ai && (
        <p className="mt-3 text-xs text-ink-muted">
          Analysed {formatDateTime(ai.created_at)}
          {ai.source && ` · Source: ${ai.source}`}
          {' · '}Destinations come from the configured routing rules, not from the AI.
        </p>
      )}

      {concern.permissions.can_request_analysis && (
        <Button variant="secondary" size="sm" className="mt-3" loading={requesting} onClick={requestAnalysis}>
          Run analysis again
        </Button>
      )}
    </div>
  )
}
