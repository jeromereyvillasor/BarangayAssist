<?php

namespace App\Http\Controllers\Api\Staff;

use App\Http\Controllers\Controller;
use App\Models\EventRequest;
use App\Models\EventRequestAttachment;
use App\Services\AttachmentStorageService;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Streams an event request document to reviewers only (E4). There is no
 * public download. Images were re-encoded on upload and may be shown inline;
 * PDFs are always sent as downloads. The headers stop the browser from
 * sniffing the type or running anything in the response.
 */
class EventRequestAttachmentController extends Controller
{
    public function __invoke(EventRequest $eventRequest, EventRequestAttachment $attachment, AttachmentStorageService $storage): StreamedResponse
    {
        Gate::authorize('downloadAttachment', $eventRequest);

        $disk = Storage::disk($storage->disk());
        if (! $disk->exists($attachment->file_path)) {
            throw new NotFoundHttpException('The attachment file is not available.');
        }

        return $disk->response($attachment->file_path, $attachment->original_name, [
            'Content-Type' => $attachment->mime_type,
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
            'Cache-Control' => 'private, no-store',
        ], $attachment->isPdf() ? 'attachment' : 'inline');
    }
}
