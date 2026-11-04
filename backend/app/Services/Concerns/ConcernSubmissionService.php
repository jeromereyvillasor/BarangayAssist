<?php

namespace App\Services\Concerns;

use App\Models\Attachment;
use App\Models\Concern;
use App\Models\ConcernStatusHistory;
use App\Services\AttachmentStorageService;
use App\Services\ReferenceNumberService;
use App\Support\PhoneNumber;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Records a public citizen concern (research FR 1–3).
 *
 * The concern, its first status-history entry, and the optional photo are
 * saved together: if any step fails, nothing is kept (including the file).
 * Status starts as "submitted". Category, office, and classifier stay empty
 * until AI-assisted review and human confirmation in later phases.
 */
class ConcernSubmissionService
{
    private const MAX_REFERENCE_ATTEMPTS = 5;

    public function __construct(
        private readonly ReferenceNumberService $references,
        private readonly AttachmentStorageService $attachments,
    ) {}

    /**
     * @param  array{barangay_id: int|string, submitter_name: string, contact_number: string, contact_email?: ?string, location: string, description: string}  $data
     */
    public function submit(array $data, ?UploadedFile $photo): Concern
    {
        for ($attempt = 1; $attempt <= self::MAX_REFERENCE_ATTEMPTS; $attempt++) {
            try {
                return $this->create($data, $photo, $this->references->concern());
            } catch (UniqueConstraintViolationException $e) {
                // Another concern already has this random reference number; draw a new one.
                if (! str_contains($e->getMessage(), 'reference')) {
                    throw $e;
                }
            }
        }

        throw new RuntimeException('Could not generate a unique concern reference number.');
    }

    private function create(array $data, ?UploadedFile $photo, string $referenceNo): Concern
    {
        $storedPath = null;

        try {
            return DB::transaction(function () use ($data, $photo, $referenceNo, &$storedPath) {
                $concern = Concern::create([
                    'reference_no' => $referenceNo,
                    'user_id' => null,
                    'barangay_id' => (int) $data['barangay_id'],
                    'submitter_name' => $data['submitter_name'],
                    'contact_number' => PhoneNumber::normalize($data['contact_number']),
                    'contact_email' => $data['contact_email'] ?? null,
                    'location' => $data['location'],
                    'description' => $data['description'],
                    'status' => 'submitted',
                ]);

                ConcernStatusHistory::create([
                    'concern_id' => $concern->concern_id,
                    'updated_by' => null,
                    'previous_status' => null,
                    'new_status' => 'submitted',
                    'remarks' => 'Concern received through the BarangayAssist public portal.',
                    'is_public' => true,
                ]);

                if ($photo !== null) {
                    $stored = $this->attachments->storeConcernPhoto($photo, $concern->concern_id);
                    $storedPath = $stored['file_path'];
                    Attachment::create(['concern_id' => $concern->concern_id, ...$stored]);
                }

                return $concern;
            });
        } catch (Throwable $e) {
            // The database rolled back; remove the file so no orphan remains.
            if ($storedPath !== null) {
                $this->attachments->delete($storedPath);
            }
            throw $e;
        }
    }
}
