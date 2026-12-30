<?php

namespace App\Modules\Core\Http\Requests;

use App\Modules\Core\Models\Attachment;
use App\Modules\Core\Services\AttachmentService;
use App\Support\Uploads\FileCheck;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\Rule;

/** POST /api/v1/attachments (S3-06): multipart, the document and `file`, a PDF, PNG or JPEG by its content, at most 5 MB (SB-09). */
final class StoreAttachmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', [Attachment::class, $this->documentType()]) ?? false;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'attachable_type' => ['required', Rule::in(array_keys(AttachmentService::types()))],
            'attachable_id' => ['required', 'integer', 'min:1'],
            'file' => [new FileCheck(FileCheck::ATTACHMENTS)],
        ];
    }

    /** The type as sent; null when it is no text. */
    public function documentType(): ?string
    {
        return is_string($type = $this->input('attachable_type')) ? $type : null;
    }

    /** The checked file. */
    public function attachment(): UploadedFile
    {
        $file = $this->file('file');

        return $file instanceof UploadedFile ? $file : throw FileCheck::invalid();
    }
}
