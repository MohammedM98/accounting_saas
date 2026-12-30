<?php

namespace App\Modules\Core\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Core\Http\Requests\ListAttachmentsRequest;
use App\Modules\Core\Http\Requests\StoreAttachmentRequest;
use App\Modules\Core\Http\Resources\AttachmentDeletedResource;
use App\Modules\Core\Http\Resources\AttachmentResource;
use App\Modules\Core\Models\Attachment;
use App\Modules\Core\Services\AttachmentService;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The attachments panel of S3-06, one set of endpoints for every document of config/attachables.php (screens S3, point 12).
 * Another company's document or file is a 404 (R-08).
 */
final class AttachmentController extends Controller
{
    public function index(ListAttachmentsRequest $request, AttachmentService $attachments): AnonymousResourceCollection
    {
        $this->authorize('viewAny', [Attachment::class, $request->documentType()]);
        $document = $attachments->document((string) $request->documentType(), $request->integer('filter.attachable_id'));

        return AttachmentResource::collection($attachments->list($document));
    }

    public function store(StoreAttachmentRequest $request, AttachmentService $attachments): AttachmentResource
    {
        $this->authorize('create', [Attachment::class, $request->documentType()]);
        $document = $attachments->document((string) $request->documentType(), $request->integer('attachable_id'));

        return new AttachmentResource($attachments->store($document, $request->attachment()));
    }

    public function show(Attachment $attachment, AttachmentService $attachments): StreamedResponse
    {
        $this->authorize('view', $attachment);

        return $attachments->stream($attachment);
    }

    public function destroy(Attachment $attachment, AttachmentService $attachments): AttachmentDeletedResource
    {
        $this->authorize('delete', $attachment);
        $attachments->delete($attachment);

        return new AttachmentDeletedResource(null);
    }
}
