<?php

namespace Database\Factories;

use App\Modules\Core\Models\DocumentSequence;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A sequence of the current company (TenantContext set by the test), by default its journal
 * entries of 2026.
 *
 * @extends Factory<DocumentSequence>
 */
class DocumentSequenceFactory extends Factory
{
    protected $model = DocumentSequence::class;

    public function definition(): array
    {
        return ['document_type' => 'journal_entry', 'series' => '2026', 'prefix' => 'JV'];
    }
}
