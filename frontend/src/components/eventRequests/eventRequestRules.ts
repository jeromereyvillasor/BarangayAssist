import { z } from 'zod'

/**
 * Client-side copies of the event request limits in config('barangayassist.event_requests').
 * The lead time, the maximum date, and the attendee limit are INTERIM values pending LGU
 * confirmation. The server validates everything again and remains the authority.
 */
export const EVENT_RULES = {
  minLeadDays: 3,
  maxAdvanceDays: 365,
  maxAttendees: 100_000,
  maxDocuments: 3,
  maxDocumentBytes: 5 * 1024 * 1024,
  documentTypes: ['image/jpeg', 'image/png', 'image/webp', 'application/pdf'],
  otherType: 'Other',
  purposeMax: 5000,
} as const

/** A local calendar date (YYYY-MM-DD) the given number of days from today. */
export function dateFromToday(days: number): string {
  const date = new Date()
  date.setDate(date.getDate() + days)
  const pad = (n: number) => String(n).padStart(2, '0')
  return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}`
}

/** The event detail fields rendered by EventDetailsFields. */
export const DETAIL_FIELDS = [
  'event_title',
  'event_type',
  'event_type_other',
  'purpose',
  'proposed_date',
  'proposed_start_time',
  'proposed_end_time',
  'proposed_venue',
  'expected_attendees',
] as const

export type DetailField = (typeof DETAIL_FIELDS)[number]

const time = /^\d{2}:\d{2}$/

/**
 * Event detail rules. The date window is checked only on new submissions; on an update the
 * server checks it only when the date changes.
 */
export function eventDetailsShape(enforceDateWindow: boolean) {
  return {
    event_title: z.string().trim().min(5, 'Enter a title of at least 5 characters.').max(200, 'Keep the title under 200 characters.'),
    event_type: z.string().min(1, 'Select the type of event or activity.'),
    event_type_other: z.string().trim().max(80, 'Keep the description under 80 characters.'),
    purpose: z
      .string()
      .trim()
      .min(20, 'Describe the purpose in at least 20 characters.')
      .max(EVENT_RULES.purposeMax, 'Keep the purpose under 5,000 characters.'),
    proposed_date: enforceDateWindow
      ? z
          .string()
          .min(1, 'Choose the proposed event date.')
          .refine((v) => v >= dateFromToday(EVENT_RULES.minLeadDays), `Choose a date at least ${EVENT_RULES.minLeadDays} days from today.`)
          .refine((v) => v <= dateFromToday(EVENT_RULES.maxAdvanceDays), `Choose a date within ${EVENT_RULES.maxAdvanceDays} days from today.`)
      : z.string().min(1, 'Choose the proposed event date.'),
    proposed_start_time: z.string().regex(time, 'Enter the start time.'),
    proposed_end_time: z.union([z.literal(''), z.string().regex(time, 'Enter the end time as HH:MM.')]),
    proposed_venue: z.string().trim().min(3, 'Enter the proposed venue or location.').max(255, 'Keep the venue under 255 characters.'),
    expected_attendees: z
      .string()
      .trim()
      .regex(/^\d+$/, 'Enter the number of participants as a whole number.')
      .refine((v) => Number(v) >= 1, 'Enter at least 1 participant.')
      .refine((v) => Number(v) <= EVENT_RULES.maxAttendees, 'Enter at most 100,000 participants.'),
  }
}

/** Rules that compare fields: the "Other" description and an end time after the start time. */
export function refineEventDetails(values: { event_type: string; event_type_other: string; proposed_start_time: string; proposed_end_time: string }, ctx: z.RefinementCtx) {
  if (values.event_type === EVENT_RULES.otherType && values.event_type_other.trim().length < 3) {
    ctx.addIssue({ code: 'custom', path: ['event_type_other'], message: 'Describe the type of event or activity.' })
  }
  if (values.proposed_end_time && values.proposed_start_time && values.proposed_end_time <= values.proposed_start_time) {
    ctx.addIssue({ code: 'custom', path: ['proposed_end_time'], message: 'The end time must be later than the start time.' })
  }
}

/** Why the chosen documents cannot be sent, or null. existingCount counts documents already on the request. */
export function documentsProblem(files: File[], existingCount = 0): string | null {
  if (files.length + existingCount > EVENT_RULES.maxDocuments) {
    return existingCount > 0
      ? `A suggestion can have at most ${EVENT_RULES.maxDocuments} documents in total; ${existingCount} already attached.`
      : `Attach at most ${EVENT_RULES.maxDocuments} documents.`
  }
  for (const file of files) {
    if (!(EVENT_RULES.documentTypes as readonly string[]).includes(file.type)) return `"${file.name}" must be a JPG, PNG, WebP, or PDF file.`
    if (file.size > EVENT_RULES.maxDocumentBytes) return `"${file.name}" is larger than 5 MB.`
  }
  return null
}
