<?php

namespace App\Services;

use GdImage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Stores resident photos on the private disk.
 *
 * Every image is decoded and re-encoded with GD before it is saved. This
 * removes all metadata (including EXIF GPS coordinates from phone cameras)
 * and rejects files that only pretend to be images. JPEG orientation is
 * applied first so the stripped image is not shown sideways.
 */
class AttachmentStorageService
{
    private const OUTPUT = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
    ];

    private const PDF = 'application/pdf';

    /**
     * PDF name objects that run scripts, open other programs, act on opening, or
     * carry other files. Names are matched as whole tokens after #xx escapes are
     * decoded. Objects inside compressed object streams are not inspected.
     */
    private const UNSAFE_PDF_NAMES = '#/(JavaScript|JS|Launch|EmbeddedFile|EmbeddedFiles|OpenAction|AA|RichMedia|XFA)(?![A-Za-z0-9])#';

    /**
     * @return array{file_path: string, original_name: string, mime_type: string, file_size: int}
     */
    public function storeConcernPhoto(UploadedFile $file, int $concernId): array
    {
        $mime = (string) $file->getMimeType();
        $binary = $this->reencodedImage($file, $mime);
        if ($binary === null) {
            throw $this->invalid();
        }

        $path = 'concerns/'.$concernId.'/'.Str::uuid()->toString().'.'.self::OUTPUT[$mime];
        Storage::disk($this->disk())->put($path, $binary);

        return [
            'file_path' => $path,
            'original_name' => $this->safeOriginalName($file),
            'mime_type' => $mime,
            'file_size' => strlen($binary),
        ];
    }

    /**
     * A supporting document for an event request (Phase 7, E4).
     *
     * - Images are decoded and re-encoded, like concern photos.
     * - PDFs cannot be re-encoded, so they are accepted only when the detected
     *   type is application/pdf, the file starts with "%PDF-", and it contains no
     *   script, launch, auto-action, or embedded-file entries. They are stored as
     *   uploaded and only ever served as downloads.
     *
     * The stored name is a UUID; the original name is cleaned and kept for display.
     *
     * @param  string  $field  validation key for error messages, e.g. "documents.0"
     * @return array{file_path: string, original_name: string, mime_type: string, file_size: int}
     */
    public function storeEventDocument(UploadedFile $file, int $eventRequestId, string $field): array
    {
        $mime = (string) $file->getMimeType();

        if ($mime === self::PDF) {
            $binary = (string) file_get_contents($file->getRealPath());
            if (! str_starts_with($binary, '%PDF-')) {
                throw ValidationException::withMessages([$field => 'This file is not a valid PDF document.']);
            }
            if (preg_match(self::UNSAFE_PDF_NAMES, $this->decodePdfNames($binary)) === 1) {
                throw ValidationException::withMessages([$field => 'This PDF contains scripts or embedded files and cannot be accepted. Upload a plain PDF or an image instead.']);
            }
            $extension = 'pdf';
        } else {
            $binary = $this->reencodedImage($file, $mime);
            if ($binary === null) {
                throw ValidationException::withMessages([$field => 'Each document must be a valid JPG, PNG, WebP, or PDF file.']);
            }
            $extension = self::OUTPUT[$mime];
        }

        $path = 'event-requests/'.$eventRequestId.'/'.Str::uuid()->toString().'.'.$extension;
        Storage::disk($this->disk())->put($path, $binary);

        return [
            'file_path' => $path,
            'original_name' => $this->safeOriginalName($file, 'document'),
            'mime_type' => $mime,
            'file_size' => strlen($binary),
        ];
    }

    public function delete(string $path): void
    {
        Storage::disk($this->disk())->delete($path);
    }

    public function disk(): string
    {
        return (string) config('barangayassist.uploads.disk', 'local');
    }

    /** The image decoded and re-encoded (embedded data stripped), or null when it is not a supported image. */
    private function reencodedImage(UploadedFile $file, string $mime): ?string
    {
        if (! isset(self::OUTPUT[$mime])) {
            return null;
        }

        $image = @imagecreatefromstring((string) file_get_contents($file->getRealPath()));
        if (! $image instanceof GdImage) {
            return null;
        }

        if ($mime === 'image/jpeg') {
            $image = $this->applyExifOrientation($image, $file->getRealPath());
        }

        $binary = $this->encode($image, $mime);
        imagedestroy($image);

        return $binary;
    }

    /** Decodes #xx escapes inside PDF names (for example /J#61vaScript) so they cannot hide from the check. */
    private function decodePdfNames(string $binary): string
    {
        return preg_replace_callback('#/[^\s/<>\[\]()%{}]+#', fn (array $m) => preg_replace_callback(
            '/#([0-9A-Fa-f]{2})/', fn (array $h) => chr(hexdec($h[1])), $m[0]
        ) ?? $m[0], $binary) ?? $binary;
    }

    private function encode(GdImage $image, string $mime): string
    {
        ob_start();
        match ($mime) {
            'image/jpeg' => imagejpeg($image, null, 85),
            'image/png' => $this->withAlpha($image, fn () => imagepng($image, null, 6)),
            'image/webp' => $this->withAlpha($image, fn () => imagewebp($image, null, 85)),
        };

        return (string) ob_get_clean();
    }

    private function withAlpha(GdImage $image, callable $write): bool
    {
        imagealphablending($image, false);
        imagesavealpha($image, true);

        return $write();
    }

    private function applyExifOrientation(GdImage $image, string $path): GdImage
    {
        $exif = function_exists('exif_read_data') ? @exif_read_data($path) : false;
        $orientation = is_array($exif) ? (int) ($exif['Orientation'] ?? 1) : 1;

        $rotated = match ($orientation) {
            3 => imagerotate($image, 180, 0),
            6 => imagerotate($image, -90, 0),
            8 => imagerotate($image, 90, 0),
            default => $image,
        };

        if ($rotated instanceof GdImage && $rotated !== $image) {
            imagedestroy($image);

            return $rotated;
        }

        return $image;
    }

    /** Keeps the resident's file name as metadata only; it is never used in the storage path. */
    private function safeOriginalName(UploadedFile $file, string $fallback = 'photo'): string
    {
        $name = preg_replace('/[^\pL\pN ._\-()]/u', '', basename($file->getClientOriginalName())) ?: $fallback;

        return Str::limit($name, 200, '');
    }

    private function invalid(): ValidationException
    {
        return ValidationException::withMessages(['photo' => 'The photo must be a valid JPG, PNG, or WebP image.']);
    }
}
