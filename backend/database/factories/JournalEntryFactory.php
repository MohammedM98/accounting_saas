<?php

namespace Database\Factories;

use App\Modules\Accounting\Models\FiscalYear;
use App\Modules\Accounting\Models\JournalEntry;
use App\Modules\Accounting\Models\Period;
use App\Modules\Accounting\Support\JournalWriteGuard;
use App\Modules\Core\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Model;

/**
 * A manual draft of the current company dated 10/03/2026, with no line; posted() gives a posted
 * entry of 100.0000 on both sides in the given year and period. Writes through JournalWriteGuard::run,
 * the way PostingService does, so tests can build rows.
 *
 * @extends Factory<JournalEntry>
 */
class JournalEntryFactory extends Factory
{
    protected $model = JournalEntry::class;

    public function definition(): array
    {
        return ['entry_date' => '2026-03-10', 'description' => 'قيد يدوي', 'created_by' => User::factory()];
    }

    public function posted(FiscalYear $year, Period $period): static
    {
        return $this->state(fn () => ['status' => 'posted', 'fiscal_year_id' => $year->id, 'period_id' => $period->id,
            'number' => 'JV-'.$year->name.'-'.fake()->unique()->numerify('#####'), 'total_debit' => '100.0000', 'total_credit' => '100.0000',
            'posted_by' => User::factory(), 'posted_at' => now()]);
    }

    /**
     * @param  (callable(array<string, mixed>): array<string, mixed>)|array<string, mixed>  $attributes
     * @return Collection<int, JournalEntry>|JournalEntry
     */
    public function create($attributes = [], ?Model $parent = null)
    {
        return JournalWriteGuard::run(fn () => parent::create($attributes, $parent));
    }
}
