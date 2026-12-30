<?php

namespace App\Modules\Core\Http\Requests;

use App\Modules\Core\Models\Attachment;
use App\Modules\Core\Services\AttachmentService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** GET /api/v1/attachments (S3-06): the document whose files are listed, both filters required; not paged, at most ten. */
final class ListAttachmentsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('viewAny', [Attachment::class, $this->documentType()]) ?? false;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'filter' => ['required', 'array:attachable_type,attachable_id'],
            'filter.attachable_type' => ['required', Rule::in(array_keys(AttachmentService::types()))],
            'filter.attachable_id' => ['required', 'integer', 'min:1'],
        ];
    }

    /** The type as sent; null when it is no text. */
    public function documentType(): ?string
    {
        return is_string($type = $this->input('filter.attachable_type')) ? $type : null;
    }
}
