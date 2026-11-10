<?php

namespace Tests\Feature\Concerns;

use App\Models\Attachment;
use App\Models\Barangay;
use App\Models\Concern;
use App\Models\ConcernStatusHistory;
use App\Services\ReferenceNumberService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ConcernSubmissionTest extends TestCase
{
    use ConcernTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    public function test_valid_submission_records_concern_history_and_photo(): void
    {
        $response = $this->submitConcern([], $this->photo())
            ->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.status', 'submitted')
            ->assertJsonStructure(['data' => ['reference_no', 'status', 'submitted_at']]);

        $reference = $response->json('data.reference_no');
        $this->assertMatchesRegularExpression(ReferenceNumberService::CONCERN_PATTERN, $reference);
        $this->assertStringStartsWith('BA-C-'.now()->format('Y').'-', $reference);

        // Nothing personal is echoed back.
        $response->assertJsonMissingPath('data.submitter_name')
            ->assertJsonMissingPath('data.contact_number')
            ->assertJsonMissingPath('data.concern_id');

        $concern = Concern::where('reference_no', $reference)->firstOrFail();
        $this->assertSame('submitted', $concern->status);
        $this->assertSame(self::PHONE_NORMALIZED, $concern->contact_number);
        $this->assertSame('maria.santos@example.test', $concern->contact_email);
        $this->assertNull($concern->user_id);
        $this->assertNull($concern->category_id);
        $this->assertNull($concern->office_id);
        $this->assertNull($concern->classified_by);

        $history = ConcernStatusHistory::where('concern_id', $concern->concern_id)->sole();
        $this->assertNull($history->previous_status);
        $this->assertSame('submitted', $history->new_status);
        $this->assertNull($history->updated_by);
        $this->assertTrue($history->is_public);

        $attachment = Attachment::where('concern_id', $concern->concern_id)->sole();
        $this->assertMatchesRegularExpression('#^concerns/'.$concern->concern_id.'/[0-9a-f-]{36}\.jpg$#', $attachment->file_path);
        $this->assertSame('streetlight.jpg', $attachment->original_name);
        $this->assertSame('image/jpeg', $attachment->mime_type);
        $this->uploadsDisk()->assertExists($attachment->file_path);
        $this->assertSame($attachment->file_size, strlen($this->uploadsDisk()->get($attachment->file_path)));
    }

    public function test_photo_is_optional(): void
    {
        $this->submitConcern(['contact_email' => ''])->assertCreated();

        $concern = Concern::sole();
        $this->assertNull($concern->contact_email);
        $this->assertSame(0, Attachment::count());
        $this->assertSame([], $this->uploadsDisk()->allFiles());
    }

    public function test_png_and_webp_photos_are_accepted(): void
    {
        $this->submitConcern([], $this->photo('drain.png'))->assertCreated();
        $this->submitConcern([], $this->photo('drain.webp'))->assertCreated();

        $this->assertEqualsCanonicalizing(['image/png', 'image/webp'], Attachment::pluck('mime_type')->all());
    }

    public function test_reference_numbers_are_random_and_unique(): void
    {
        $references = collect(range(1, 4))->map(fn () => $this->submitConcern()->assertCreated()->json('data.reference_no'));

        $this->assertCount(4, $references->unique());
        $references->each(fn ($ref) => $this->assertMatchesRegularExpression(ReferenceNumberService::CONCERN_PATTERN, $ref));
    }

    public function test_a_reference_collision_draws_a_new_number(): void
    {
        $this->mock(ReferenceNumberService::class, function ($mock) {
            $mock->shouldReceive('concern')->andReturn('BA-C-2026-AAAAAAAA', 'BA-C-2026-AAAAAAAA', 'BA-C-2026-BBBBBBBB');
        });

        $this->submitConcern()->assertCreated()->assertJsonPath('data.reference_no', 'BA-C-2026-AAAAAAAA');
        $this->submitConcern()->assertCreated()->assertJsonPath('data.reference_no', 'BA-C-2026-BBBBBBBB');

        $this->assertSame(2, Concern::count());
        $this->assertSame(2, ConcernStatusHistory::count());
    }

    public function test_fields_reserved_for_staff_cannot_be_set_by_residents(): void
    {
        $this->submitConcern([
            'category_id' => 1,
            'office_id' => 1,
            'status' => 'resolved',
            'classified_by' => 1,
            'user_id' => 1,
            'reference_no' => 'BA-C-2026-CHOSEN99',
        ])->assertCreated();

        $concern = Concern::sole();
        $this->assertSame('submitted', $concern->status);
        $this->assertNull($concern->category_id);
        $this->assertNull($concern->office_id);
        $this->assertNull($concern->classified_by);
        $this->assertNull($concern->user_id);
        $this->assertNotSame('BA-C-2026-CHOSEN99', $concern->reference_no);
    }

    /** @return array<string, array{0: array<string, mixed>, 1: string}> */
    public static function invalidInputProvider(): array
    {
        return [
            'missing name' => [['submitter_name' => ''], 'submitter_name'],
            'invalid mobile number' => [['contact_number' => '12345'], 'contact_number'],
            'landline is not a mobile number' => [['contact_number' => '(043) 288-1234'], 'contact_number'],
            'invalid email' => [['contact_email' => 'not-an-email'], 'contact_email'],
            'missing location' => [['location' => ''], 'location'],
            'description too short' => [['description' => 'Too short'], 'description'],
            'unknown barangay' => [['barangay_id' => 9999], 'barangay_id'],
        ];
    }

    #[DataProvider('invalidInputProvider')]
    public function test_invalid_input_is_rejected(array $overrides, string $field): void
    {
        $this->submitConcern($overrides)->assertStatus(422)->assertJsonValidationErrors([$field]);

        $this->assertSame(0, Concern::count());
    }

    public function test_inactive_barangays_cannot_be_selected(): void
    {
        $barangay = Barangay::where('barangay_name', 'Tawas')->firstOrFail();
        $barangay->update(['status' => 'inactive']);

        $this->submitConcern(['barangay_id' => $barangay->barangay_id])->assertStatus(422)->assertJsonValidationErrors(['barangay_id']);
    }

    public function test_photo_must_be_a_real_image_of_an_allowed_type_and_size(): void
    {
        $cases = [
            'pdf' => UploadedFile::fake()->create('report.pdf', 100, 'application/pdf'),
            'gif' => UploadedFile::fake()->image('animation.gif'),
            'text disguised as jpg' => UploadedFile::fake()->createWithContent('photo.jpg', 'this is not an image'),
            'too large' => UploadedFile::fake()->image('huge.jpg')->size(config('barangayassist.uploads.max_kb') + 1),
            'too many pixels' => UploadedFile::fake()->image('wide.jpg', config('barangayassist.uploads.max_dimension') + 1, 10),
        ];

        foreach ($cases as $label => $file) {
            $this->submitConcern([], $file)->assertStatus(422)->assertJsonValidationErrors(['photo'], 'errors', $label);
        }

        $this->assertSame(0, Concern::count());
        $this->assertSame([], $this->uploadsDisk()->allFiles());
    }

    public function test_only_one_photo_can_be_attached(): void
    {
        $data = $this->validConcern();
        $data['photo'] = [$this->photo('a.jpg'), $this->photo('b.jpg')];

        $this->post('/api/v1/public/concerns', $data, ['Accept' => 'application/json'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['photo']);

        $this->assertSame(0, Concern::count());
    }

    public function test_photo_metadata_including_location_is_removed(): void
    {
        $photo = UploadedFile::fake()->createWithContent('with-exif.jpg', $this->jpegWithExif('SECRET-GPS-14.1021N-121.4843E'));

        $this->submitConcern([], $photo)->assertCreated();

        $stored = $this->uploadsDisk()->get(Attachment::sole()->file_path);
        $this->assertStringNotContainsString('SECRET-GPS', $stored);
        $this->assertStringNotContainsString('Exif', $stored);
        $this->assertNotFalse(@imagecreatefromstring($stored), 'The stored file must still be a valid image.');
    }

    public function test_submissions_are_rate_limited_per_ip(): void
    {
        config(['barangayassist.rate_limits.concern_submit_max' => 2]);

        $this->submitConcern()->assertCreated();
        $this->submitConcern()->assertCreated();
        $this->submitConcern()->assertStatus(429)->assertHeader('Retry-After')->assertJsonPath('success', false);

        $this->assertSame(2, Concern::count());
    }

    /** A real JPEG with an APP1/EXIF segment holding the given text (stands in for GPS data). */
    private function jpegWithExif(string $secret): string
    {
        $image = imagecreatetruecolor(40, 30);
        ob_start();
        imagejpeg($image);
        $jpeg = (string) ob_get_clean();
        imagedestroy($image);

        $text = $secret."\0";
        // Big-endian TIFF header, one IFD entry: ImageDescription (0x010E), ASCII, stored at offset 26.
        $tiff = 'MM'.pack('n', 42).pack('N', 8)
            .pack('n', 1)
            .pack('nnNN', 0x010E, 2, strlen($text), 26)
            .pack('N', 0)
            .$text;
        $app1 = "Exif\0\0".$tiff;
        $segment = "\xFF\xE1".pack('n', strlen($app1) + 2).$app1;

        return substr($jpeg, 0, 2).$segment.substr($jpeg, 2);
    }
}
