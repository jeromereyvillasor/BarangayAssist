<?php

namespace App\Services\EventRequests;

use App\Http\Requests\EventRequests\EventRequestRules;
use App\Models\EventRequest;
use App\Models\EventRequestAttachment;
use App\Models\EventRequestHistory;
use App\Services\AttachmentStorageService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Throwable;

/**
 * The requester's update to a request returned For Revision (E2).
 *
 * The requester may change the event details and contact email and add
 * documents (up to the overall limit), with a required response note. The
 * request returns to For Review, and a public "resubmitted" history entry
 * records the response and a field-by-field change summary. The barangay,
 * organizer, and mobile number cannot change. Runs in one transaction with
 * the request row locked; new files are removed if anything fails.
 */
class EventRequestResubmissionService
{
    public const NOT_WAITING_MESSAGE = 'This suggestion is not waiting for your update.';

    private const LABELS = [
        'event_title' => 'Title',
        'event_type' => 'Event type',
        'purpose' => 'Purpose and justification',
        'proposed_date' => 'Proposed date',
        'proposed_start_time' => 'Start time',
        'proposed_end_time' => 'End time',
        'proposed_venue' => 'Venue',
        'expected_attendees' => 'Expected attendees',
        'contact_email' => 'Contact email',
    ];

    /** Long or personal values are summarized without their content. */
    private const SUMMARIZED = ['purpose', 'contact_email'];

    public function __construct(
        private readonly AttachmentStorageService $attachments,
        private readonly EventRequestDuplicateGuard $duplicates,
    ) {}

    /**
     * @param  array<string, mixed>  $data  validated fields from ResubmitEventRequestRequest
     * @param  array<int, UploadedFile>  $documents
     */
    public function resubmit(EventRequest $verified, array $data, array $documents): EventRequest
    {
        // A new title or date could collide with another open request of the same
        // mobile number, so that update takes the same duplicate lock as a submission,
        // around the whole transaction. Updates that keep both run without a lock.
        $current = $this->values($verified);
        $next = $this->merge($current, $data);
        if ($next['event_title'] === $current['event_title'] && $next['proposed_date'] === $current['proposed_date']) {
            return $this->apply($verified, $data, $documents);
        }

        return $this->duplicates->exclusively(
            $verified->contact_number,
            $next['proposed_date'],
            $next['event_title'],
            fn () => $this->apply($verified, $data, $documents),
        );
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<int, UploadedFile>  $documents
     */
    private function apply(EventRequest $verified, array $data, array $documents): EventRequest
    {
        $stored = [];

        try {
            return DB::transaction(function () use ($verified, $data, $documents, &$stored) {
                $eventRequest = EventRequest::whereKey($verified->event_request_id)->lockForUpdate()->firstOrFail();
                if ($eventRequest->status !== 'for_revision') {
                    throw new ConflictHttpException(self::NOT_WAITING_MESSAGE);
                }

                $current = $this->values($eventRequest);
                $next = $this->merge($current, $data);
                $this->validateBusinessRules($eventRequest, $current, $next, count($documents));

                $changes = [];
                foreach (self::LABELS as $field => $label) {
                    if ($current[$field] === $next[$field]) {
                        continue;
                    }
                    $changes[] = in_array($field, self::SUMMARIZED, true)
                        ? "{$label} updated"
                        : "{$label}: ".($current[$field] ?? 'none').' → '.($next[$field] ?? 'none');
                }

                $eventRequest->update([
                    ...$next,
                    'proposed_start_time' => $next['proposed_start_time'].':00',
                    'proposed_end_time' => $next['proposed_end_time'] === null ? null : $next['proposed_end_time'].':00',
                    'status' => 'for_review',
                ]);

                foreach (array_values($documents) as $index => $document) {
                    $file = $this->attachments->storeEventDocument($document, $eventRequest->event_request_id, "documents.{$index}");
                    $stored[] = $file['file_path'];
                    EventRequestAttachment::create(['event_request_id' => $eventRequest->event_request_id, ...$file]);
                }

                $summary = ($changes === [] ? 'none' : implode('; ', $changes))
                    .($documents === [] ? '' : '; documents added: '.count($documents));

                EventRequestHistory::create([
                    'event_request_id' => $eventRequest->event_request_id,
                    'reviewed_by' => null,
                    'decision' => 'resubmitted',
                    'previous_status' => 'for_revision',
                    'new_status' => 'for_review',
                    'remarks' => "Requester response: {$data['response_note']}\nChanges: {$summary}",
                    'is_public' => true,
                ]);

                return $eventRequest->fresh();
            });
        } catch (Throwable $e) {
            foreach ($stored as $path) {
                $this->attachments->delete($path);
            }
            throw $e;
        }
    }

    /** @return array<string, mixed> the editable values in comparable form */
    private function values(EventRequest $eventRequest): array
    {
        return [
            'event_title' => $eventRequest->event_title,
            'event_type' => $eventRequest->event_type,
            'purpose' => $eventRequest->purpose,
            'proposed_date' => $eventRequest->proposed_date->toDateString(),
            'proposed_start_time' => substr((string) $eventRequest->proposed_start_time, 0, 5),
            'proposed_end_time' => $eventRequest->proposed_end_time === null ? null : substr((string) $eventRequest->proposed_end_time, 0, 5),
            'proposed_venue' => $eventRequest->proposed_venue,
            'expected_attendees' => (int) $eventRequest->expected_attendees,
            'contact_email' => $eventRequest->contact_email,
        ];
    }

    /**
     * Applies the submitted fields. An empty contact email keeps the stored one;
     * an explicitly empty end time clears it.
     *
     * @return array<string, mixed>
     */
    private function merge(array $current, array $data): array
    {
        $next = $current;
        foreach (['event_title', 'purpose', 'proposed_date', 'proposed_start_time', 'proposed_venue'] as $field) {
            if (isset($data[$field])) {
                $next[$field] = $data[$field];
            }
        }
        if (isset($data['event_type'])) {
            $next['event_type'] = EventRequestRules::storedType($data['event_type'], $data['event_type_other'] ?? null);
        }
        if (array_key_exists('proposed_end_time', $data)) {
            $next['proposed_end_time'] = $data['proposed_end_time'];
        }
        if (isset($data['expected_attendees'])) {
            $next['expected_attendees'] = (int) $data['expected_attendees'];
        }
        if (! empty($data['contact_email'])) {
            $next['contact_email'] = $data['contact_email'];
        }

        return $next;
    }

    /** Rules that depend on the stored request: date limits (only for a new date), times, document total, duplicates. */
    private function validateBusinessRules(EventRequest $eventRequest, array $current, array $next, int $newDocuments): void
    {
        $messages = EventRequestRules::messages();
        $errors = [];

        if ($next['proposed_date'] !== $current['proposed_date']) {
            if ($next['proposed_date'] < EventRequestRules::earliestDate()) {
                $errors['proposed_date'] = $messages['proposed_date.after_or_equal'];
            } elseif ($next['proposed_date'] > EventRequestRules::latestDate()) {
                $errors['proposed_date'] = $messages['proposed_date.before_or_equal'];
            }
        }
        if ($next['proposed_end_time'] !== null && $next['proposed_end_time'] <= $next['proposed_start_time']) {
            $errors['proposed_end_time'] = $messages['proposed_end_time.after'];
        }
        $max = (int) config('barangayassist.event_requests.max_documents');
        if ($newDocuments > 0 && $eventRequest->attachments()->count() + $newDocuments > $max) {
            $errors['documents'] = "A request can have at most {$max} documents in total.";
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        if ($next['event_title'] !== $current['event_title'] || $next['proposed_date'] !== $current['proposed_date']) {
            $this->duplicates->check($eventRequest->contact_number, $next['proposed_date'], $next['event_title'], $eventRequest->event_request_id);
        }
    }
}
