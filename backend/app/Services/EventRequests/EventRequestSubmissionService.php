<?php

namespace App\Services\EventRequests;

use App\Http\Requests\EventRequests\EventRequestRules;
use App\Models\EventRequest;
use App\Models\EventRequestAttachment;
use App\Models\EventRequestHistory;
use App\Services\AttachmentStorageService;
use App\Services\ReferenceNumberService;
use App\Support\PhoneNumber;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Records a public event request (research FR 123–125).
 *
 * The request, its first history entry, and any documents are saved together:
 * if a step fails, nothing is kept, including stored files. Status starts as
 * "submitted"; only authorized personnel change it afterwards. Nothing here
 * approves, rejects, or uses AI.
 */
class EventRequestSubmissionService
{
    public const RECEIVED_REMARK = 'Event suggestion received through the BarangayAssist public portal.';

    private const MAX_REFERENCE_ATTEMPTS = 5;

    public function __construct(
        private readonly ReferenceNumberService $references,
        private readonly AttachmentStorageService $attachments,
        private readonly EventRequestDuplicateGuard $duplicates,
    ) {}

    /**
     * @param  array<string, mixed>  $data  validated fields from StoreEventRequestRequest
     * @param  array<int, UploadedFile>  $documents
     */
    public function submit(array $data, array $documents): EventRequest
    {
        $contact = PhoneNumber::normalize($data['contact_number']);

        // Identical submissions wait for each other here, so the second one sees the
        // first one's committed request and is refused as a duplicate.
        return $this->duplicates->exclusively($contact, $data['proposed_date'], $data['event_title'], function () use ($data, $contact, $documents) {
            $this->duplicates->check($contact, $data['proposed_date'], $data['event_title']);

            for ($attempt = 1; $attempt <= self::MAX_REFERENCE_ATTEMPTS; $attempt++) {
                try {
                    return $this->create($data, $contact, $documents, $this->references->eventRequest());
                } catch (UniqueConstraintViolationException $e) {
                    // Another request already has this random reference number; draw a new one.
                    if (! str_contains($e->getMessage(), 'reference')) {
                        throw $e;
                    }
                }
            }

            throw new RuntimeException('Could not generate a unique event request reference number.');
        });
    }

    /** @param  array<int, UploadedFile>  $documents */
    private function create(array $data, string $contact, array $documents, string $referenceNo): EventRequest
    {
        $stored = [];

        try {
            return DB::transaction(function () use ($data, $contact, $documents, $referenceNo, &$stored) {
                $eventRequest = EventRequest::create([
                    'reference_no' => $referenceNo,
                    'user_id' => null,
                    'barangay_id' => (int) $data['barangay_id'],
                    'organizer_name' => $data['organizer_name'],
                    'contact_number' => $contact,
                    'contact_email' => $data['contact_email'] ?? null,
                    'event_title' => $data['event_title'],
                    'event_type' => EventRequestRules::storedType($data['event_type'], $data['event_type_other'] ?? null),
                    'purpose' => $data['purpose'],
                    'proposed_date' => $data['proposed_date'],
                    'proposed_start_time' => $data['proposed_start_time'].':00',
                    'proposed_end_time' => isset($data['proposed_end_time']) ? $data['proposed_end_time'].':00' : null,
                    'proposed_venue' => $data['proposed_venue'],
                    'expected_attendees' => (int) $data['expected_attendees'],
                    'status' => 'submitted',
                ]);

                EventRequestHistory::create([
                    'event_request_id' => $eventRequest->event_request_id,
                    'reviewed_by' => null,
                    'decision' => 'submitted',
                    'previous_status' => null,
                    'new_status' => 'submitted',
                    'remarks' => self::RECEIVED_REMARK,
                    'is_public' => true,
                ]);

                foreach (array_values($documents) as $index => $document) {
                    $file = $this->attachments->storeEventDocument($document, $eventRequest->event_request_id, "documents.{$index}");
                    $stored[] = $file['file_path'];
                    EventRequestAttachment::create(['event_request_id' => $eventRequest->event_request_id, ...$file]);
                }

                return $eventRequest;
            });
        } catch (Throwable $e) {
            // The database rolled back; remove stored files so no orphan remains.
            foreach ($stored as $path) {
                $this->attachments->delete($path);
            }
            throw $e;
        }
    }
}
