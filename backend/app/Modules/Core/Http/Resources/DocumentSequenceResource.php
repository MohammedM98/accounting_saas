<?php

namespace App\Modules\Core\Http\Resources;

use App\Modules\Core\Models\DocumentSequence;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One row of the numbering tab of S1-12, read-only (screens S1, point 14); `example` is the number
 * the next document of the type takes, as Sequence::next writes it (`SI-2026-00001`).
 *
 * @mixin DocumentSequence
 */
final class DocumentSequenceResource extends JsonResource
{
    public function __construct(DocumentSequence $resource)
    {
        parent::__construct($resource);
    }

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'document_type' => $this->document_type,
            'series' => $this->series,
            'prefix' => $this->prefix,
            'next_number' => $this->next_number,
            'padding' => $this->padding,
            'example' => $this->resource->example(),
        ];
    }
}
