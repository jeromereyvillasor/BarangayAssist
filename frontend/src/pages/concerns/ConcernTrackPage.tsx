import { useState, type ReactNode } from 'react'
import { useForm } from 'react-hook-form'
import { zodResolver } from '@hookform/resolvers/zod'
import { Link, useSearchParams } from 'react-router-dom'
import { z } from 'zod'
import { Badge } from '../../components/common/Badge'
import { Button } from '../../components/common/Button'
import { Container } from '../../components/common/Container'
import { PageHeader } from '../../components/common/PageHeader'
import { ConcernProgress, StatusTimeline } from '../../components/common/StatusTimeline'
import { Alert } from '../../components/feedback/Alert'
import { Field } from '../../components/forms/Field'
import { Input } from '../../components/forms/controls'
import { toApiError } from '../../services/api/client'
import { concernService } from '../../services/concerns/concernService'
import type { PublicConcern } from '../../types/concern'
import { formatDateTime } from '../../utils/format'
import { concernStatusLabels, concernStatusTones } from '../../utils/labels'

const trackSchema = z.object({
  reference_no: z.string().trim().min(1, 'Enter the reference number you received after submitting.'),
  contact_number: z.string().trim().min(1, 'Enter the mobile number you used when submitting.'),
})

type TrackValues = z.infer<typeof trackSchema>

function Detail({ label, children }: { label: string; children: ReactNode }) {
  return (
    <div className="border-b border-line py-3 sm:grid sm:grid-cols-[12rem_1fr] sm:gap-4">
      <dt className="text-label text-ink-muted">{label}</dt>
      <dd className="mt-0.5 text-sm sm:mt-0">{children}</dd>
    </div>
  )
}

function Result({ concern }: { concern: PublicConcern }) {
  return (
    <section aria-labelledby="result-heading" className="mt-10 max-w-4xl">
      <div className="flex flex-wrap items-center gap-3 border-b border-line pb-4">
        <h2 id="result-heading" className="font-mono text-xl font-semibold tracking-wide">
          {concern.reference_no}
        </h2>
        <Badge tone={concernStatusTones[concern.status]}>{concernStatusLabels[concern.status]}</Badge>
      </div>

      <div className="mt-6">
        <ConcernProgress status={concern.status} />
      </div>

      <div className="mt-10 grid gap-10 lg:grid-cols-[minmax(0,1fr)_20rem]">
        <div>
          <h3 className="text-heading">Concern details</h3>
          <dl className="mt-3 border-t border-line">
            <Detail label="Category">{concern.category ?? <span className="text-ink-muted">Not yet classified</span>}</Detail>
            <Detail label="Assigned office">{concern.assigned_office ?? <span className="text-ink-muted">Not yet assigned</span>}</Detail>
            <Detail label="Barangay">{concern.barangay ?? '—'}</Detail>
            <Detail label="Location">{concern.location}</Detail>
            <Detail label="Submitted">{formatDateTime(concern.submitted_at)}</Detail>
            <Detail label="Last update">{formatDateTime(concern.last_updated_at)}</Detail>
            <Detail label="Description">
              <span className="whitespace-pre-line">{concern.description}</span>
            </Detail>
          </dl>
        </div>

        <div>
          <h3 className="text-heading">Status history</h3>
          <div className="mt-4">
            <StatusTimeline
              entries={[...concern.timeline].reverse().map((entry, i) => ({
                key: `${entry.updated_at}-${i}`,
                status: entry.status,
                remarks: entry.remarks,
                updatedAt: entry.updated_at,
                isResolution: entry.is_resolution,
              }))}
            />
          </div>
        </div>
      </div>
    </section>
  )
}

export function ConcernTrackPage() {
  const [params] = useSearchParams()
  const [concern, setConcern] = useState<PublicConcern | null>(null)
  const [formError, setFormError] = useState<{ title: string; message: string } | null>(null)

  const {
    register,
    handleSubmit,
    formState: { errors, isSubmitting },
  } = useForm<TrackValues>({
    resolver: zodResolver(trackSchema),
    defaultValues: { reference_no: params.get('ref') ?? '', contact_number: '' },
  })

  async function onSubmit(values: TrackValues) {
    setFormError(null)
    setConcern(null)
    try {
      setConcern(await concernService.track(values.reference_no, values.contact_number))
    } catch (error) {
      const apiError = toApiError(error)
      setFormError({
        title: apiError.status === 404 ? 'No matching concern' : apiError.status === 429 ? 'Please wait before trying again' : 'Tracking is unavailable',
        message: apiError.message,
      })
    }
  }

  return (
    <Container className="py-12">
      <PageHeader
        eyebrow="Citizen Concerns"
        title="Track a Citizen Concern"
        description="Enter the reference number you received and the mobile number you used when submitting."
      />

      <form onSubmit={handleSubmit(onSubmit)} noValidate className="mt-8 max-w-4xl border border-line bg-surface p-5 sm:p-6" aria-label="Track a concern">
        <div className="grid gap-5 sm:grid-cols-[1fr_1fr_auto] sm:items-start">
          <Field label="Reference number" required error={errors.reference_no?.message} hint="Example: BA-C-2026-7K4MQ9XD">
            {(p) => <Input {...p} {...register('reference_no')} autoComplete="off" className="font-mono uppercase placeholder:font-sans placeholder:normal-case" />}
          </Field>
          <Field label="Mobile number used" required error={errors.contact_number?.message}>
            {(p) => <Input {...p} {...register('contact_number')} type="tel" inputMode="tel" autoComplete="tel" />}
          </Field>
          <Button type="submit" loading={isSubmitting} className="sm:mt-[26px]">
            Track concern
          </Button>
        </div>
        <p className="mt-4 text-xs text-ink-muted">For your privacy, the tracking page never shows the name or contact details of the person who submitted the concern.</p>
      </form>

      {formError && (
        <Alert tone={formError.title === 'No matching concern' ? 'warning' : 'danger'} title={formError.title} className="mt-6 max-w-4xl">
          {formError.message}
        </Alert>
      )}

      {concern && <Result concern={concern} />}

      {!concern && (
        <p className="mt-8 text-sm">
          Have not submitted yet?{' '}
          <Link to="/concerns/submit" className="font-medium">
            Submit a concern
          </Link>
        </p>
      )}
    </Container>
  )
}
