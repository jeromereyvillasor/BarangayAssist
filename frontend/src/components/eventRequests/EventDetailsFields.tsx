import type { UseFormRegisterReturn } from 'react-hook-form'
import { Field } from '../forms/Field'
import { Input, Select, Textarea } from '../forms/controls'
import { type DetailField, EVENT_RULES } from './eventRequestRules'

interface EventDetailsFieldsProps {
  /** register() of the parent form, limited to the event detail fields. */
  bind: (name: DetailField) => UseFormRegisterReturn
  errors: Partial<Record<DetailField, string | undefined>>
  eventTypes: { data: string[] | null; loading: boolean; error: unknown }
  eventType: string
  purposeLength: number
  /** Date limits for the date picker (new submissions only). */
  minDate?: string
  maxDate?: string
}

/** The event or activity fields shared by the submission form and the update form. */
export function EventDetailsFields({ bind, errors, eventTypes, eventType, purposeLength, minDate, maxDate }: EventDetailsFieldsProps) {
  return (
    <>
      <Field label="Event or activity title" required error={errors.event_title}>
        {(p) => <Input {...p} {...bind('event_title')} maxLength={200} />}
      </Field>

      <div className="grid gap-5 sm:grid-cols-2">
        <Field label="Type of event or activity" required error={errors.event_type ?? (eventTypes.error ? 'The event types could not be loaded.' : undefined)}>
          {(p) => (
            <Select {...p} {...bind('event_type')} disabled={eventTypes.loading || !!eventTypes.error}>
              <option value="">{eventTypes.loading ? 'Loading types…' : 'Select type'}</option>
              {eventTypes.data?.map((type) => (
                <option key={type} value={type}>
                  {type}
                </option>
              ))}
            </Select>
          )}
        </Field>
        {eventType === EVENT_RULES.otherType && (
          <Field label="Describe the type" required error={errors.event_type_other}>
            {(p) => <Input {...p} {...bind('event_type_other')} maxLength={80} />}
          </Field>
        )}
      </div>

      <Field
        label="Purpose and justification"
        required
        error={errors.purpose}
        hint={`What the event is for and why it is being requested. ${purposeLength.toLocaleString()} / ${EVENT_RULES.purposeMax.toLocaleString()} characters`}
      >
        {(p) => <Textarea {...p} {...bind('purpose')} rows={5} maxLength={EVENT_RULES.purposeMax} />}
      </Field>

      <div className="grid gap-5 sm:grid-cols-3">
        <Field
          label="Proposed date"
          required
          error={errors.proposed_date}
          hint={minDate ? `At least ${EVENT_RULES.minLeadDays} days from today.` : undefined}
        >
          {(p) => <Input {...p} {...bind('proposed_date')} type="date" min={minDate} max={maxDate} />}
        </Field>
        <Field label="Start time" required error={errors.proposed_start_time}>
          {(p) => <Input {...p} {...bind('proposed_start_time')} type="time" />}
        </Field>
        <Field label="End time" error={errors.proposed_end_time}>
          {(p) => <Input {...p} {...bind('proposed_end_time')} type="time" />}
        </Field>
      </div>

      <div className="grid gap-5 sm:grid-cols-[1fr_14rem]">
        <Field label="Proposed venue or location" required error={errors.proposed_venue} hint="For example, the barangay covered court or a specific purok.">
          {(p) => <Input {...p} {...bind('proposed_venue')} maxLength={255} />}
        </Field>
        <Field label="Expected participants" required error={errors.expected_attendees}>
          {(p) => <Input {...p} {...bind('expected_attendees')} type="number" inputMode="numeric" min={1} max={EVENT_RULES.maxAttendees} step={1} />}
        </Field>
      </div>
    </>
  )
}
