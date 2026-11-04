import { useState, type FormEvent } from 'react'
import { useNavigate } from 'react-router-dom'
import { Button } from '../../../components/common/Button'
import { Field } from '../../../components/forms/Field'
import { Input } from '../../../components/forms/controls'
import { cn } from '../../../utils/cn'

type TrackType = 'concern' | 'event'

const options: Array<{ value: TrackType; label: string; path: string; hint: string }> = [
  { value: 'concern', label: 'Citizen Concern', path: '/concerns/track', hint: 'Example: BA-C-2026-7K4MQ9XD' },
  // The event request reference format is defined with the event request module (Phase 7).
  { value: 'event', label: 'Event Request', path: '/event-requests/track', hint: 'Use the reference number shown after you submitted your event request.' },
]

/** Quick entry point to the tracking pages; verification happens on the tracking page itself. */
export function TrackPanel() {
  const navigate = useNavigate()
  const [type, setType] = useState<TrackType>('concern')
  const [reference, setReference] = useState('')
  const [error, setError] = useState<string>()

  function handleSubmit(e: FormEvent) {
    e.preventDefault()
    const ref = reference.trim().toUpperCase()
    if (!ref) {
      setError('Enter the reference number you received after submitting.')
      return
    }
    navigate(`${selected.path}?ref=${encodeURIComponent(ref)}`)
  }

  const selected = options.find((o) => o.value === type)!

  return (
    <form onSubmit={handleSubmit} noValidate className="border border-line bg-surface" aria-labelledby="track-heading">
      <div className="border-b border-line px-5 py-4">
        <h2 id="track-heading" className="text-heading">
          Track a submission
        </h2>
        <p className="mt-0.5 text-sm text-ink-muted">Use the reference number issued when you submitted.</p>
      </div>

      <div className="space-y-4 px-5 py-5">
        <fieldset>
          <legend className="text-label mb-1.5 text-ink">Submission type</legend>
          <div className="grid grid-cols-2 rounded-md border border-line-strong p-0.5">
            {options.map((o) => (
              <label
                key={o.value}
                className={cn(
                  'cursor-pointer rounded-sm px-3 py-1.5 text-center text-sm font-medium transition-colors has-focus-visible:outline-2 has-focus-visible:outline-brand',
                  type === o.value ? 'bg-brand text-white' : 'text-ink hover:bg-subtle',
                )}
              >
                <input type="radio" name="track-type" value={o.value} checked={type === o.value} onChange={() => setType(o.value)} className="sr-only" />
                {o.label}
              </label>
            ))}
          </div>
        </fieldset>

        <Field label="Reference number" required error={error} hint={selected.hint}>
          {(props) => (
            <Input
              {...props}
              value={reference}
              onChange={(e) => {
                setReference(e.target.value)
                setError(undefined)
              }}
              placeholder="Enter reference number"
              autoComplete="off"
              className="uppercase placeholder:normal-case"
            />
          )}
        </Field>

        <Button type="submit" className="w-full">
          Continue to tracking
        </Button>
        <p className="text-xs text-ink-muted">You will be asked to verify the contact number used in your submission.</p>
      </div>
    </form>
  )
}
