<?php

namespace App\Modules\Core\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** The answer of POST /api/v1/email/verification-notification and of POST /api/v1/forgot-password. */
final class EmailSentResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return ['sent' => true];
    }
}
