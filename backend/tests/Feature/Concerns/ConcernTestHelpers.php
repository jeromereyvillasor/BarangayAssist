<?php

namespace Tests\Feature\Concerns;

use App\Models\Barangay;
use Illuminate\Http\UploadedFile;
use Illuminate\Testing\TestResponse;

/**
 * Shared helpers for concern tests. Every test using these runs on the
 * in-memory SQLite database with isolated temp storage (see Tests\TestCase).
 */
trait ConcernTestHelpers
{
    protected const PHONE = '+63 917 123 4567';

    protected const PHONE_NORMALIZED = '09171234567';

    /** @return array<string, mixed> */
    protected function validConcern(array $overrides = []): array
    {
        return [
            'barangay_id' => Barangay::where('barangay_name', 'Poblacion')->value('barangay_id'),
            'submitter_name' => 'Maria Santos',
            'contact_number' => self::PHONE,
            'contact_email' => 'Maria.Santos@Example.test',
            'location' => 'Purok 3, near the basketball court',
            'description' => 'The streetlight near the basketball court has not worked for three nights.',
            ...$overrides,
        ];
    }

    protected function submitConcern(array $overrides = [], ?UploadedFile $photo = null): TestResponse
    {
        $data = $this->validConcern($overrides);
        if ($photo !== null) {
            $data['photo'] = $photo;
        }

        return $this->post('/api/v1/public/concerns', $data, ['Accept' => 'application/json']);
    }

    protected function photo(string $name = 'streetlight.jpg', int $width = 800, int $height = 600): UploadedFile
    {
        return UploadedFile::fake()->image($name, $width, $height);
    }
}
