<?php

namespace App\Modules\Trade\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** The answer of a draft deleted (DELETE /api/v1/invoices/{id}). */
final class InvoiceDeletedResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return ['deleted' => true];
    }
}
