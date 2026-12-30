<?php

namespace App\Modules\Core\Http\Resources;

use App\Modules\Core\Models\Attachment;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A file of the attachments panel (S3-06 part 5). Its storage path never leaves the server (SB-09).
 *
 * @mixin Attachment
 */
final class AttachmentResource extends JsonResource
{
    public function __construct(Attachment $resource)
    {
        parent::__construct($resource);
    }

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'original_name' => $this->original_name,
            'mime_type' => $this->mime_type,
            'size' => $this->size,
            'uploaded_by' => ['id' => $this->uploadedBy->id, 'name' => $this->uploadedBy->name],
            'created_at' => $this->created_at?->toIso8601ZuluString(),
        ];
    }
}
