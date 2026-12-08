<?php

namespace App\Modules\Core\Http\Requests;

use App\Modules\Core\Models\TenantSetting;
use App\Modules\Core\Services\LogoService;
use App\Support\Uploads\FileCheck;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;

/** POST /api/v1/settings/logo (S1-12): multipart `file`, a PNG or JPEG by its content, at most 5 MB (SB-09) and LogoService::MAX_SIDE pixels (decision 78). */
final class UploadLogoRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('manage', TenantSetting::class) ?? false;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['file' => [new FileCheck(FileCheck::IMAGES, LogoService::MAX_SIDE)]];
    }

    /** The checked file. */
    public function logo(): UploadedFile
    {
        $file = $this->file('file');

        return $file instanceof UploadedFile ? $file : throw FileCheck::invalid();
    }
}
