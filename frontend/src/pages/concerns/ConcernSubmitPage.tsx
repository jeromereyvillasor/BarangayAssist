import { useState, type ReactNode } from 'react'
import { useForm, useWatch } from 'react-hook-form'
import { zodResolver } from '@hookform/resolvers/zod'
import { Link } from 'react-router-dom'
import { z } from 'zod'
import { Button, ButtonLink } from '../../components/common/Button'
import { Container } from '../../components/common/Container'
import { PageHeader } from '../../components/common/PageHeader'
import { Alert } from '../../components/feedback/Alert'
import { Field } from '../../components/forms/Field'
import { FileInput } from '../../components/forms/FileInput'
import { Input, Select, Textarea } from '../../components/forms/controls'
import { useAsync } from '../../hooks/useAsync'
import { toApiError } from '../../services/api/client'
import { lookupService } from '../../services/api/lookups'
import { concernService } from '../../services/concerns/concernService'
import type { ConcernReceipt } from '../../types/concern'
import { formatDateTime } from '../../utils/format'
import { normalizePhilippineMobile } from '../../utils/phone'

const MAX_PHOTO_BYTES = 5 * 1024 * 1024
const PHOTO_TYPES = ['image/jpeg', 'image/png', 'image/webp']
const DESCRIPTION_MAX = 5000

const concernSchema = z.object({
  submitter_name: z.string().trim().min(2, 'Enter your full name.').max(150, 'Keep the name under 150 characters.'),
  contact_number: z
    .string()
    .trim()
    .min(1, 'Enter your mobile number.')
    .refine((value) => normalizePhilippineMobile(value) !== null, 'Enter a valid Philippine mobile number, for example 0917 123 4567.'),
  contact_email: z.union([z.literal(''), z.string().trim().email('Enter a valid email address, or leave it blank.').max(190)]),
  barangay_id: z.string().min(1, 'Select the barangay where the concern is located.'),
  location: z.string().trim().min(3, 'Enter the specific location, such as the purok, street, or a nearby landmark.').max(255),
  description: z.string().trim().min(15, 'Describe the concern in at least 15 characters.').max(DESCRIPTION_MAX, 'Keep the description under 5,000 characters.'),
})

type ConcernValues = z.infer<typeof concernSchema>
type FieldName = keyof ConcernValues

const emptyValues: ConcernValues = { submitter_name: '', contact_number: '', contact_email: '', barangay_id: '', location: '', description: '' }

function photoProblem(file: File): string | null {
  if (!PHOTO_TYPES.includes(file.type)) return 'The photo must be a JPG, PNG, or WebP image.'
  if (file.size > MAX_PHOTO_BYTES) return 'The photo must not be larger than 5 MB.'
  return null
}

function FormSection({ step, title, description, children }: { step: number; title: string; description?: string; children: ReactNode }) {
  return (
    <fieldset className="border-t border-line pt-6 first:border-t-0 first:pt-0">
      <legend className="sr-only">{title}</legend>
      <div className="mb-5 flex items-baseline gap-3">
        <span className="text-sm font-semibold text-brand tabular-nums">{String(step).padStart(2, '0')}</span>
        <div>
          <h2 className="text-heading">{title}</h2>
          {description && <p className="text-sm text-ink-muted">{description}</p>}
        </div>
      </div>
      <div className="space-y-5">{children}</div>
    </fieldset>
  )
}

function Confirmation({ receipt, onSubmitAnother }: { receipt: ConcernReceipt; onSubmitAnother: () => void }) {
  const [copied, setCopied] = useState(false)

  async function copy() {
    try {
      await navigator.clipboard.writeText(receipt.reference_no)
      setCopied(true)
    } catch {
      setCopied(false)
    }
  }

  return (
    <Container className="py-12">
      <div className="max-w-2xl">
        <p className="text-eyebrow text-brand">Concern submitted</p>
        <h1 className="text-title mt-1">Your concern has been received</h1>
        <p className="mt-2 text-ink-muted">Submitted {formatDateTime(receipt.submitted_at)}. Authorized personnel will review it.</p>

        <div className="mt-8 border border-line border-t-[3px] border-t-brand bg-surface px-6 py-5">
          <p className="text-label text-ink-muted">Reference number</p>
          <p className="mt-1 font-mono text-2xl font-semibold tracking-wide break-all text-ink sm:text-3xl" aria-live="polite">
            {receipt.reference_no}
          </p>
          <Button variant="secondary" size="sm" className="mt-4" onClick={() => void copy()}>
            {copied ? 'Copied' : 'Copy reference number'}
          </Button>
        </div>

        <Alert tone="warning" title="Keep this reference number" className="mt-6">
          You need the reference number and the mobile number you entered to track this concern. The number cannot be recovered if it is lost.
        </Alert>

        <div className="mt-8 flex flex-wrap gap-3">
          <ButtonLink to={`/concerns/track?ref=${encodeURIComponent(receipt.reference_no)}`}>Track this concern</ButtonLink>
          <Button variant="secondary" onClick={onSubmitAnother}>
            Submit another concern
          </Button>
          <ButtonLink to="/" variant="ghost">
            Return to home
          </ButtonLink>
        </div>
      </div>
    </Container>
  )
}

export function ConcernSubmitPage() {
  const barangays = useAsync(lookupService.barangays)
  const [photo, setPhoto] = useState<File | null>(null)
  const [photoError, setPhotoError] = useState<string>()
  const [formError, setFormError] = useState<string | null>(null)
  const [receipt, setReceipt] = useState<ConcernReceipt | null>(null)

  const {
    register,
    handleSubmit,
    setError,
    reset,
    control,
    formState: { errors, isSubmitting },
  } = useForm<ConcernValues>({ resolver: zodResolver(concernSchema), defaultValues: emptyValues })

  const descriptionLength = useWatch({ control, name: 'description' }).length

  function choosePhoto(file: File | null) {
    setPhoto(file)
    setPhotoError(file ? (photoProblem(file) ?? undefined) : undefined)
  }

  async function onSubmit(values: ConcernValues) {
    setFormError(null)
    if (photo && photoProblem(photo)) return

    try {
      const result = await concernService.submit({ ...values, barangay_id: Number(values.barangay_id), photo })
      setReceipt(result)
      window.scrollTo(0, 0)
    } catch (error) {
      const apiError = toApiError(error)
      const fieldErrors = Object.entries(apiError.fieldErrors)
      if (apiError.status === 422 && fieldErrors.length > 0) {
        for (const [field, messages] of fieldErrors) {
          if (field === 'photo') setPhotoError(messages[0])
          else if (field in emptyValues) setError(field as FieldName, { message: messages[0] })
        }
        setFormError('Some fields need your attention. Review the highlighted entries.')
      } else {
        setFormError(apiError.message)
      }
    }
  }

  function submitAnother() {
    reset(emptyValues)
    setPhoto(null)
    setPhotoError(undefined)
    setFormError(null)
    setReceipt(null)
    window.scrollTo(0, 0)
  }

  if (receipt) {
    return <Confirmation receipt={receipt} onSubmitAnother={submitAnother} />
  }

  return (
    <Container className="py-12">
      <PageHeader
        eyebrow="Citizen Concerns"
        title="Submit a Citizen Concern"
        description="Report a community concern to your barangay or the municipal LGU. No account is needed."
      />

      <Alert tone="warning" title="Not for emergencies" className="mt-6 max-w-3xl">
        This form is not monitored as an emergency channel. For emergencies, contact your barangay hall or the appropriate emergency services directly.
      </Alert>

      <div className="mt-10 grid gap-12 lg:grid-cols-[minmax(0,1fr)_18rem]">
        <form onSubmit={handleSubmit(onSubmit)} noValidate className="max-w-3xl space-y-8" aria-label="Citizen concern form">
          {formError && (
            <Alert tone="danger" title="The concern was not submitted">
              {formError}
            </Alert>
          )}

          <FormSection step={1} title="Your contact information" description="Used by personnel to follow up and to verify tracking requests.">
            <Field label="Full name" required error={errors.submitter_name?.message}>
              {(p) => <Input {...p} {...register('submitter_name')} autoComplete="name" />}
            </Field>
            <div className="grid gap-5 sm:grid-cols-2">
              <Field label="Mobile number" required error={errors.contact_number?.message} hint="Example: 0917 123 4567">
                {(p) => <Input {...p} {...register('contact_number')} type="tel" inputMode="tel" autoComplete="tel" />}
              </Field>
              <Field label="Email address" error={errors.contact_email?.message}>
                {(p) => <Input {...p} {...register('contact_email')} type="email" inputMode="email" autoComplete="email" />}
              </Field>
            </div>
          </FormSection>

          <FormSection step={2} title="Where is the concern?">
            <Field
              label="Barangay"
              required
              error={errors.barangay_id?.message ?? (barangays.error ? 'The barangay list could not be loaded.' : undefined)}
            >
              {(p) => (
                <Select {...p} {...register('barangay_id')} disabled={barangays.loading || !!barangays.error}>
                  <option value="">{barangays.loading ? 'Loading barangays…' : 'Select barangay'}</option>
                  {barangays.data?.map((b) => (
                    <option key={b.barangay_id} value={b.barangay_id}>
                      {b.barangay_name}
                    </option>
                  ))}
                </Select>
              )}
            </Field>
            {barangays.error && (
              <Button variant="secondary" size="sm" onClick={barangays.reload}>
                Reload barangay list
              </Button>
            )}
            <Field label="Specific location" required error={errors.location?.message} hint="Purok, street, or a nearby landmark.">
              {(p) => <Input {...p} {...register('location')} />}
            </Field>
          </FormSection>

          <FormSection step={3} title="Describe the concern">
            <Field
              label="Description"
              required
              error={errors.description?.message}
              hint={`Describe what happened in your own words. ${descriptionLength.toLocaleString()} / ${DESCRIPTION_MAX.toLocaleString()} characters`}
            >
              {(p) => <Textarea {...p} {...register('description')} rows={6} maxLength={DESCRIPTION_MAX} />}
            </Field>
            <FileInput
              label="Supporting photo"
              accept={PHOTO_TYPES.join(',')}
              value={photo}
              onChange={choosePhoto}
              error={photoError}
              hint="One JPG, PNG, or WebP image, up to 5 MB. Location data stored in the photo is removed when it is saved."
            />
          </FormSection>

          <div className="border-t border-line pt-6">
            <Button type="submit" size="lg" loading={isSubmitting} disabled={!!photoError}>
              Submit concern
            </Button>
          </div>
        </form>

        <aside className="space-y-6 text-sm lg:border-l lg:border-line lg:pl-8">
          <div>
            <h2 className="font-semibold">What happens next</h2>
            <ol className="mt-2 list-decimal space-y-1.5 pl-4 text-ink-muted">
              <li>You receive a reference number.</li>
              <li>Authorized personnel review the concern and decide where it goes.</li>
              <li>You follow its status with your reference and mobile number.</li>
            </ol>
          </div>
          <div>
            <h2 className="font-semibold">Your privacy</h2>
            <p className="mt-2 text-ink-muted">
              Your name and contact details are visible only to authorized LGU and barangay personnel. They are never shown on the tracking page.
            </p>
          </div>
          <p>
            <Link to="/concerns/track" className="font-medium">
              Already submitted? Track a concern
            </Link>
          </p>
        </aside>
      </div>
    </Container>
  )
}
