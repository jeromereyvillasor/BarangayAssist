<?php

namespace Tests\Feature\EventRequests;

use App\Models\EventRequestAttachment;
use App\Services\AttachmentStorageService;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Admin\AdminTestCase;

/**
 * Supporting documents (E4): up to 3 files of 5 MB; images re-encoded; PDFs
 * checked and stored privately under UUID names.
 */
class EventRequestDocumentTest extends AdminTestCase
{
    use EventRequestTestHelpers;

    public function test_images_and_a_plain_pdf_are_stored_privately_under_uuid_names(): void
    {
        $eventRequest = $this->submitted([], [$this->image('venue photo.jpg'), $this->pdf('Endorsement <letter>.pdf')]);

        $attachments = EventRequestAttachment::orderBy('attachment_id')->get();
        $this->assertCount(2, $attachments);
        foreach ($attachments as $attachment) {
            $this->assertMatchesRegularExpression('#^event-requests/'.$eventRequest->event_request_id.'/[0-9a-f-]{36}\.(jpg|pdf)$#', $attachment->file_path);
            $this->uploadsDisk()->assertExists($attachment->file_path);
        }
        $this->assertSame(['venue photo.jpg', 'Endorsement letter.pdf'], $attachments->pluck('original_name')->all(), 'names cleaned, not used as paths');
        $this->assertSame(['image/jpeg', 'application/pdf'], $attachments->pluck('mime_type')->all());
        $this->assertSame(self::PLAIN_PDF, $this->uploadsDisk()->get($attachments[1]->file_path), 'PDFs are stored as uploaded');
        $this->assertArrayNotHasKey('file_path', $attachments[0]->toArray());
    }

    public function test_images_are_re_encoded(): void
    {
        // A JPEG with extra bytes appended after the image data.
        $original = UploadedFile::fake()->image('venue.jpg', 400, 300);
        $content = file_get_contents($original->getRealPath())."<?php echo 'hidden'; ?>";
        $this->submitted([], [UploadedFile::fake()->createWithContent('venue.jpg', $content)]);

        $stored = $this->uploadsDisk()->get(EventRequestAttachment::sole()->file_path);
        $this->assertStringNotContainsString('hidden', $stored);
        $this->assertNotFalse(imagecreatefromstring($stored));
    }

    /** @return array<string, array{string}> */
    public static function unsafePdfs(): array
    {
        return [
            'JavaScript action' => ["%PDF-1.4\n1 0 obj << /S /JavaScript /JS (app.alert(1)) >> endobj\n%%EOF\n"],
            'open action' => ["%PDF-1.4\n1 0 obj << /Type /Catalog /OpenAction 2 0 R >> endobj\n%%EOF\n"],
            'launch action' => ["%PDF-1.4\n1 0 obj << /S /Launch /F (cmd.exe) >> endobj\n%%EOF\n"],
            'embedded file' => ["%PDF-1.4\n1 0 obj << /Type /EmbeddedFile >> endobj\n%%EOF\n"],
            'additional actions' => ["%PDF-1.4\n1 0 obj << /AA << /O 2 0 R >> >> endobj\n%%EOF\n"],
            'hex-escaped name' => ["%PDF-1.4\n1 0 obj << /S /J#61vaScript /JS (x) >> endobj\n%%EOF\n"],
        ];
    }

    #[DataProvider('unsafePdfs')]
    public function test_pdfs_with_scripts_actions_or_embedded_files_are_refused(string $content): void
    {
        $this->submitEventRequest([], [$this->pdf('letter.pdf', $content)])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['documents.0' => 'This PDF contains scripts or embedded files and cannot be accepted. Upload a plain PDF or an image instead.']);
        $this->assertSame([], $this->uploadsDisk()->allFiles());
    }

    public function test_a_file_reported_as_pdf_without_a_pdf_header_is_refused(): void
    {
        $fake = UploadedFile::fake()->create('letter.pdf', 10, 'application/pdf');

        $this->expectException(ValidationException::class);
        app(AttachmentStorageService::class)->storeEventDocument($fake, 1, 'documents.0');
    }

    public function test_disguised_and_unsupported_files_are_refused(): void
    {
        $this->submitEventRequest([], [UploadedFile::fake()->createWithContent('letter.pdf', 'just some text')])
            ->assertUnprocessable()->assertJsonValidationErrors('documents.0');
        $this->submitEventRequest([], [UploadedFile::fake()->createWithContent('photo.jpg', "<?php echo 'x'; ?>")])
            ->assertUnprocessable()->assertJsonValidationErrors('documents.0');
        $this->submitEventRequest([], [UploadedFile::fake()->create('notes.docx', 10, 'application/vnd.openxmlformats-officedocument.wordprocessingml.document')])
            ->assertUnprocessable()->assertJsonValidationErrors(['documents.0' => 'Each document must be a JPG, PNG, WebP, or PDF file.']);
    }

    public function test_at_most_three_documents_of_five_megabytes(): void
    {
        $this->submitEventRequest([], [$this->image('a.jpg'), $this->image('b.jpg'), $this->image('c.jpg'), $this->image('d.jpg')])
            ->assertUnprocessable()->assertJsonValidationErrors(['documents' => 'Attach at most 3 documents.']);

        $this->submitEventRequest([], [UploadedFile::fake()->create('large.pdf', 5121, 'application/pdf')])
            ->assertUnprocessable()->assertJsonValidationErrors(['documents.0' => 'Each document must be 5 MB or smaller.']);

        $this->submitEventRequest([], [$this->image('a.jpg'), $this->image('b.jpg'), $this->pdf()])->assertCreated();
        $this->assertSame(3, EventRequestAttachment::count());
    }
}
