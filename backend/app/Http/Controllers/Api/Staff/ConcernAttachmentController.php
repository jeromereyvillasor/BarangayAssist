<?php

namespace App\Http\Controllers\Api\Staff;

use App\Http\Controllers\Controller;
use App\Models\Attachment;
use App\Models\Concern;
use App\Services\AttachmentStorageService;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Streams a private supporting photo after the ConcernPolicy check. The route
 * uses scoped bindings, so an attachment ID from another concern is a 404.
 */
class ConcernAttachmentController extends Controller
{
    public function __invoke(Concern $concern, Attachment $attachment, AttachmentStorageService $storage): StreamedResponse
    {
        Gate::authorize('downloadAttachment', $concern);

        $disk = Storage::disk($storage->disk());
        if (! $disk->exists($attachment->file_path)) {
            throw new NotFoundHttpException('The attachment file is not available.');
        }

        // Images were re-encoded on upload, so inline display is safe; the headers
        // below stop the browser from sniffing or running anything in the response.
        return $disk->response($attachment->file_path, $attachment->original_name, [
            'Content-Type' => $attachment->mime_type,
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
            'Cache-Control' => 'private, no-store',
        ], 'inline');
    }
}
