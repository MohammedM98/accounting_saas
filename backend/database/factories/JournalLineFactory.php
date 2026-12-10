<?php

namespace Database\Factories;

use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Models\Currency;
use App\Modules\Accounting\Models\JournalEntry;
use App\Modules\Accounting\Models\JournalLine;
use App\Modules\Accounting\Support\JournalWriteGuard;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Model;

/**
 * Line 1 of a new draft of the current company: a debit of 100.0000 at rate 1 on a new account and
 * currency, base amounts 0 as a draft keeps them; a second line of one entry needs its own line_no.
 * Writes through JournalWriteGuard::run, the way PostingService does, so tests can build rows.
 *
 * @extends Factory<JournalLine>
 */
class JournalLineFactory extends Factory
{
    protected $model = JournalLine::class;

    public function definition(): array
    {
        return ['journal_entry_id' => JournalEntry::factory(), 'line_no' => 1, 'account_id' => Account::factory(),
            'currency_id' => Currency::factory(), 'exchange_rate' => '1', 'debit' => '100.0000', 'credit' => '0.0000'];
    }

    /**
     * @param  (callable(array<string, mixed>): array<string, mixed>)|array<string, mixed>  $attributes
     * @return Collection<int, JournalLine>|JournalLine
     */
    public function create($attributes = [], ?Model $parent = null)
    {
        return JournalWriteGuard::run(fn () => parent::create($attributes, $parent));
    }
}
