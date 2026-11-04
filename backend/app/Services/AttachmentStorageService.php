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

    /**
     * @return array{file_path: string, original_name: string, mime_type: string, file_size: int}
     */
    public function storeConcernPhoto(UploadedFile $file, int $concernId): array
    {
        $mime = (string) $file->getMimeType();
        if (! isset(self::OUTPUT[$mime])) {
            throw $this->invalid();
        }

        $image = @imagecreatefromstring((string) file_get_contents($file->getRealPath()));
        if (! $image instanceof GdImage) {
            throw $this->invalid();
        }

        if ($mime === 'image/jpeg') {
            $image = $this->applyExifOrientation($image, $file->getRealPath());
        }

        $binary = $this->encode($image, $mime);
        imagedestroy($image);

        $path = 'concerns/'.$concernId.'/'.Str::uuid()->toString().'.'.self::OUTPUT[$mime];
        Storage::disk($this->disk())->put($path, $binary);

        return [
            'file_path' => $path,
            'original_name' => $this->safeOriginalName($file),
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
    private function safeOriginalName(UploadedFile $file): string
    {
        $name = preg_replace('/[^\pL\pN ._\-()]/u', '', basename($file->getClientOriginalName())) ?: 'photo';

        return Str::limit($name, 200, '');
    }

    private function invalid(): ValidationException
    {
        return ValidationException::withMessages(['photo' => 'The photo must be a valid JPG, PNG, or WebP image.']);
    }
}
