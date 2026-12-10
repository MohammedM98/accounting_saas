<?php

namespace App\Modules\Accounting\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** The answer of an account or a cost center deleted (DELETE /api/v1/accounts/{id}, /api/v1/cost-centers/{id}). */
final class AccountDeletedResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return ['deleted' => true];
    }
}
