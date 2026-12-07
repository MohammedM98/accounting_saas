<?php

namespace App\Modules\Core\Models;

use App\Support\Audited;
use App\Support\BelongsToTenant;
use Database\Factories\DocumentSequenceFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * The next number of one document type in one series (a fiscal year's name) of a company
 * (database section 3). Only the `Sequence` helper moves `next_number` (R-07, PK-03-P3-03).
 *
 * @property int $id
 * @property int $tenant_id
 * @property string $document_type
 * @property string $series
 * @property string $prefix
 * @property int $next_number
 * @property int $padding
 */
#[UseFactory(DocumentSequenceFactory::class)]
class DocumentSequence extends Model
{
    use Audited;
    use BelongsToTenant;

    /** @use HasFactory<DocumentSequenceFactory> */
    use HasFactory;

    /** next_number and padding are never filled from input: only Sequence moves next_number. */
    protected $fillable = ['document_type', 'series', 'prefix'];

    /**
     * Not audited: the document that takes the number writes its own row (PK-03).
     *
     * @var list<string>
     */
    protected array $auditExcept = ['next_number'];

    /** The columns' defaults, also on a new instance before it is read back. */
    protected $attributes = ['series' => '', 'next_number' => 1, 'padding' => 5];

    /** The number the next document of this row takes: `prefix-series-` and `next_number` padded to `padding` (`SI-2026-00001`). */
    public function example(): string
    {
        return sprintf('%s-%s-%s', $this->prefix, $this->series, str_pad((string) $this->next_number, $this->padding, '0', STR_PAD_LEFT));
    }

    protected function casts(): array
    {
        return ['next_number' => 'integer', 'padding' => 'integer'];
    }
}
