<?php

namespace App\Http\Requests\EventRequests;

use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Field rules shared by the public submission and resubmission requests
 * (Phase 7). The event types and the date and attendee limits come from
 * config('barangayassist.event_requests') and are interim values pending LGU
 * confirmation (E3, E5).
 */
final class EventRequestRules
{
    /** Fields a requester may change when updating a request that is For Revision (E2). */
    public const EDITABLE = [
        'event_title', 'event_type', 'event_type_other', 'purpose', 'proposed_date',
        'proposed_start_time', 'proposed_end_time', 'proposed_venue', 'expected_attendees', 'contact_email',
    ];

    /**
     * @param  bool  $partial  resubmission: every field optional; date limits and the
     *                         end-after-start rule are checked against the stored
     *                         request in EventRequestResubmissionService
     * @return array<string, array<int, mixed>>
     */
    public static function details(bool $partial): array
    {
        $config = config('barangayassist.event_requests');
        $required = $partial ? 'sometimes' : 'required';

        $date = ['bail', $required, 'date_format:Y-m-d'];
        $end = ['nullable', 'date_format:H:i'];
        if (! $partial) {
            $date[] = 'after_or_equal:'.self::earliestDate();
            $date[] = 'before_or_equal:'.self::latestDate();
            $end[] = 'after:proposed_start_time';
        }

        return [
            'event_title' => [$required, 'string', 'min:5', 'max:200'],
            'event_type' => [$required, 'string', Rule::in($config['types'])],
            'event_type_other' => ['nullable', 'string', 'min:3', 'max:80', 'required_if:event_type,'.$config['other_type']],
            'purpose' => [$required, 'string', 'min:20', 'max:5000'],
            'proposed_date' => $date,
            'proposed_start_time' => [$required, 'date_format:H:i'],
            'proposed_end_time' => $end,
            'proposed_venue' => [$required, 'string', 'min:3', 'max:255'],
            'expected_attendees' => [$required, 'integer', 'min:1', 'max:'.$config['max_attendees']],
            'contact_email' => ['nullable', 'string', 'email', 'max:190'],
        ];
    }

    /** @return array<string, array<int, mixed>> */
    public static function documents(): array
    {
        $config = config('barangayassist.event_requests');

        return [
            'documents' => ['nullable', 'array', 'max:'.$config['max_documents']],
            'documents.*' => [
                'bail',
                'file',
                'mimes:'.implode(',', $config['document_mimes']),
                'mimetypes:'.implode(',', $config['document_mimetypes']),
                'max:'.$config['document_max_kb'],
            ],
        ];
    }

    /** @return array<string, string> */
    public static function messages(): array
    {
        $config = config('barangayassist.event_requests');

        return [
            'event_title.required' => 'Enter the event or activity title.',
            'event_title.min' => 'Enter a title of at least 5 characters.',
            'event_type.required' => 'Select the type of event or activity.',
            'event_type.in' => 'Select an event type from the list.',
            'event_type_other.required_if' => 'Describe the type of event or activity.',
            'purpose.required' => 'Describe the purpose of the event and why it is being requested.',
            'purpose.min' => 'Describe the purpose in at least 20 characters.',
            'proposed_date.required' => 'Choose the proposed event date.',
            'proposed_date.date_format' => 'Enter the date as YYYY-MM-DD.',
            'proposed_date.after_or_equal' => "Choose a date at least {$config['min_lead_days']} days from today.",
            'proposed_date.before_or_equal' => "Choose a date within {$config['max_advance_days']} days from today.",
            'proposed_start_time.required' => 'Enter the start time.',
            'proposed_start_time.date_format' => 'Enter the start time as HH:MM.',
            'proposed_end_time.date_format' => 'Enter the end time as HH:MM.',
            'proposed_end_time.after' => 'The end time must be later than the start time.',
            'proposed_venue.required' => 'Enter the proposed venue or location.',
            'expected_attendees.required' => 'Enter the expected number of participants.',
            'expected_attendees.integer' => 'Enter the number of participants as a whole number.',
            'expected_attendees.min' => 'Enter at least 1 participant.',
            'expected_attendees.max' => 'Enter at most '.number_format($config['max_attendees']).' participants.',
            'contact_email.email' => 'Enter a valid email address, or leave it blank.',
            'documents.max' => "Attach at most {$config['max_documents']} documents.",
            'documents.*.mimes' => 'Each document must be a JPG, PNG, WebP, or PDF file.',
            'documents.*.mimetypes' => 'Each document must be a JPG, PNG, WebP, or PDF file.',
            'documents.*.max' => 'Each document must be 5 MB or smaller.',
        ];
    }

    /** Removes control characters (keeping line breaks and tabs) and trims every text field. */
    public static function clean(Request $request, array $fields): void
    {
        $clean = static fn (mixed $value): mixed => is_string($value) ? trim(preg_replace('/[^\P{C}\n\t]/u', '', $value) ?? '') : $value;

        $merged = [];
        foreach ($fields as $field) {
            if ($request->has($field)) {
                $merged[$field] = $clean($request->input($field));
            }
        }
        if (array_key_exists('contact_email', $merged)) {
            $merged['contact_email'] = $merged['contact_email'] === '' || $merged['contact_email'] === null ? null : strtolower((string) $merged['contact_email']);
        }
        if (array_key_exists('event_type_other', $merged) && $merged['event_type_other'] === '') {
            $merged['event_type_other'] = null;
        }

        $request->merge($merged);
    }

    /** The value stored in event_requests.event_type: the selected type, or "Other: <description>". */
    public static function storedType(string $type, ?string $other): string
    {
        return $type === config('barangayassist.event_requests.other_type') ? 'Other: '.$other : $type;
    }

    public static function earliestDate(): string
    {
        return today()->addDays((int) config('barangayassist.event_requests.min_lead_days'))->toDateString();
    }

    public static function latestDate(): string
    {
        return today()->addDays((int) config('barangayassist.event_requests.max_advance_days'))->toDateString();
    }
}
